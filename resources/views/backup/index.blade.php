<x-app-layout>
    <x-slot name="header"><h2 class="h2 fw-semibold">Backups da empresa</h2></x-slot>

    <div class="container-xxl pb-5">
        <div class="d-flex flex-column gap-4">
            @if (session('status'))
                <div class="alert alert-success">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="alert alert-danger"><ul class="mb-0">@foreach ($errors->all() as $erro)<li>{{ $erro }}</li>@endforeach</ul></div>
            @endif
            <div class="alert alert-warning">
                Os backups automáticos dependem da configuração do agendador no servidor. As cópias locais são mantidas por 5 dias após a geração de um novo backup.
                Baixe regularmente o arquivo e guarde-o fora da VPS; salve a senha separadamente.
                A restauração é assistida pelo responsável pelo sistema.
            </div>
            @if (empty($backups) || $backups[0]['data'] < now()->subHours(26)->timestamp)
                <div class="alert alert-danger">Não há backup recente nesta empresa. Verifique o agendador e os registros do servidor.</div>
            @endif
            <div class="card border-0 shadow-sm rounded-4"><div class="card-body p-4">
                <p>A cópia contém dados operacionais e imagens locais da empresa. Não inclui senhas de usuários, chaves de integração, sessões, assinaturas, faturas do sistema ou payloads de integração.</p>
                <div class="row g-4">
                    <div class="col-md-6">
                        <form method="POST" action="{{ route('backup.gerar') }}">
                            @csrf
                            <label for="password-gerar" class="form-label">Sua senha de acesso</label>
                            <input id="password-gerar" type="password" name="password" required autocomplete="current-password" class="form-control mb-2">
                            <button type="submit" class="btn btn-primary rounded-pill px-4">Gerar backup agora</button>
                        </form>
                    </div>
                    <div class="col-md-6">
                        <form method="POST" action="{{ route('backup.senha') }}">
                            @csrf
                            <label for="password-senha" class="form-label">Sua senha de acesso</label>
                            <input id="password-senha" type="password" name="password" required autocomplete="current-password" class="form-control mb-2">
                            <button type="submit" class="btn btn-outline-primary rounded-pill px-4">Consultar senha do arquivo</button>
                        </form>
                    </div>
                </div>
            </div></div>
            <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
                <div class="table-responsive"><table class="table align-middle mb-0">
                    <thead><tr><th class="px-4">Data</th><th>Tamanho</th><th>Download</th></tr></thead>
                    <tbody>
                        @forelse ($backups as $backup)
                            <tr>
                                <td class="px-4">{{ \Illuminate\Support\Carbon::createFromTimestamp($backup['data'])->format('d/m/Y H:i') }}</td>
                                <td>{{ number_format($backup['tamanho'] / 1024, 1, ',', '.') }} KB</td>
                                <td>
                                    <form method="POST" action="{{ route('backup.download', $backup['nome']) }}" class="d-flex gap-2">
                                        @csrf
                                        <input aria-label="Sua senha de acesso" type="password" name="password" required autocomplete="current-password" placeholder="Sua senha de acesso" class="form-control">
                                        <button class="btn btn-outline-primary rounded-pill" type="submit">Baixar</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td class="px-4 py-4" colspan="3">Nenhum backup disponível.</td></tr>
                        @endforelse
                    </tbody>
                </table></div>
            </div>
        </div>
    </div>
</x-app-layout>
