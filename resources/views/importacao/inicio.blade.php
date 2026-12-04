<x-app-layout>
    <x-slot name="header">
        <h2 class="h2 fw-semibold">Importar {{ $tipo }}</h2>
    </x-slot>

    <div class="container-xxl pb-5">
        <div class="card border-0 shadow-sm rounded-4">
            <div class="card-body p-4">
                @if ($errors->any())
                    <div class="alert alert-danger"><ul class="mb-0">@foreach ($errors->all() as $erro)<li>{{ $erro }}</li>@endforeach</ul></div>
                @endif
                <p>Envie uma planilha CSV ou XLSX com cabeçalho e até 500 linhas de dados. Na próxima etapa você poderá relacionar as colunas e conferir os resultados antes de importar.</p>
                <ul>
                    <li>Cadastros existentes não serão alterados; linhas inválidas ou duplicadas serão informadas no relatório.</li>
                    <li>Use apenas uma aba no XLSX, sem fórmulas. No CSV, use codificação UTF-8.</li>
                    <li>Formate CPF/CNPJ, CEP, telefone e códigos como texto para preservar zeros à esquerda.</li>
                    @if ($tipo === 'produtos')
                        <li>Categorias devem existir e estar ativas nesta empresa. O limite do plano será respeitado.</li>
                    @endif
                </ul>
                <p><a href="{{ route('importacao.modelo', $tipo) }}">Baixar planilha modelo CSV</a></p>
                <form action="{{ route('importacao.mapear', $tipo) }}" method="POST" enctype="multipart/form-data">
                    @csrf
                    <label for="arquivo" class="form-label fw-semibold">Arquivo (até 2 MB)</label>
                    <input id="arquivo" name="arquivo" type="file" accept=".csv,.xlsx" required class="form-control mb-3">
                    <button class="btn btn-primary rounded-pill px-4" type="submit">Continuar</button>
                    <a class="btn btn-light rounded-pill px-4" href="{{ route($tipo.'.index') }}">Voltar</a>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
