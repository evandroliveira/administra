<x-app-layout>
    <x-slot name="header"><h2 class="h2 fw-semibold">Senha dos backups da empresa</h2></x-slot>
    <div class="container-xxl pb-5">
        <div class="card border-0 shadow-sm rounded-4"><div class="card-body p-4">
            <p>Guarde esta senha em local seguro, separado dos arquivos de backup. Ela é necessária para abrir os arquivos ZIP.</p>
            <p>Se a chave do sistema for alterada, backups antigos continuarão exigindo esta senha. Não a compartilhe com pessoas não autorizadas.</p>
            <code class="text-break user-select-all">{{ $senha }}</code>
            <div class="mt-4"><a class="btn btn-light rounded-pill px-4" href="{{ route('backup.index') }}">Voltar</a></div>
        </div></div>
    </div>
</x-app-layout>
