<x-app-layout>
    <x-slot name="header">
        <h2 class="h2 fw-semibold">{{ $confirmado ? 'Resultado da importação' : 'Prévia da importação' }} — {{ $tipo }}</h2>
    </x-slot>

    <div class="container-xxl pb-5">
        @php
            $validos = collect($resultado)->filter(fn ($item) => empty($item['erros']))->count();
            $invalidos = count($resultado) - $validos;
        @endphp
        <div class="alert alert-info rounded-4">
            {{ $confirmado ? 'Importados' : 'Prontos para importar' }}: {{ $validos }}.
            Não importados por erros ou duplicidade: {{ $invalidos }}.
            @if (! $confirmado)
                Os dados serão validados novamente na confirmação; alterações no cadastro ou no plano podem mudar o resultado.
            @endif
        </div>
        <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>Linha</th><th>Nome</th><th>Situação</th><th>Dados</th></tr></thead>
                    <tbody>
                        @forelse ($resultado as $item)
                            <tr>
                                <td>{{ $item['linha'] }}</td>
                                <td>{{ $item['dados']['nome'] ?? '—' }}</td>
                                <td>
                                    @if ($item['erros'])
                                        <ul class="text-danger mb-0">@foreach ($item['erros'] as $erro)<li>{{ $erro }}</li>@endforeach</ul>
                                    @else
                                        {{ $confirmado ? 'Importado' : 'Válido' }}
                                    @endif
                                </td>
                                <td>
                                    <details><summary>Conferir</summary>
                                        <dl class="mb-0">@foreach ($item['dados'] as $campo => $valor)<dt>{{ $campo }}</dt><dd>{{ $valor }}</dd>@endforeach</dl>
                                    </details>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4">Nenhuma linha de dados encontrada.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <div class="mt-4">
            @if (! $confirmado && $validos > 0)
                <form method="POST" action="{{ route('importacao.confirmar', $tipo) }}" class="d-inline">
                    @csrf
                    <input type="hidden" name="token" value="{{ $token }}">
                    <button type="submit" class="btn btn-primary rounded-pill px-4">Importar {{ $validos }} registro(s) válidos</button>
                </form>
            @endif
            <a class="btn btn-light rounded-pill px-4" href="{{ route('importacao.inicio', $tipo) }}">Nova importação</a>
            <a class="btn btn-light rounded-pill px-4" href="{{ route($tipo.'.index') }}">Voltar à lista</a>
        </div>
    </div>
</x-app-layout>
