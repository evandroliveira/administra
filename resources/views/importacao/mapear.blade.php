<x-app-layout>
    <x-slot name="header">
        <h2 class="h2 fw-semibold">Relacionar colunas — {{ $tipo }}</h2>
    </x-slot>

    <div class="container-xxl pb-5">
        <div class="card border-0 shadow-sm rounded-4">
            <div class="card-body p-4">
                <p>Confira as colunas sugeridas e selecione as correspondências. Campos não informados seguem as regras do cadastro normal.</p>
                @if ($errors->any())
                    <div class="alert alert-danger"><ul class="mb-0">@foreach ($errors->all() as $erro)<li>{{ $erro }}</li>@endforeach</ul></div>
                @endif
                <form method="POST" action="{{ route('importacao.previa', $tipo) }}">
                    @csrf
                    <input type="hidden" name="token" value="{{ $token }}">
                    <div class="row g-3">
                        @foreach ($campos as $campo => $rotulo)
                            @php
                                $sugerida = array_search($campo, array_map(fn ($valor) => mb_strtolower(trim($valor)), $cabecalho), true);
                            @endphp
                            <div class="col-md-6 col-xl-4">
                                <label for="mapa-{{ $campo }}" class="form-label">{{ $rotulo }}</label>
                                <select id="mapa-{{ $campo }}" name="mapa[{{ $campo }}]" class="form-select">
                                    <option value="">Não importar</option>
                                    @foreach ($cabecalho as $indice => $coluna)
                                        <option value="{{ $indice }}" @selected((string) old('mapa.'.$campo, $sugerida === false ? '' : $sugerida) === (string) $indice)>
                                            {{ $coluna !== '' ? $coluna : 'Coluna '.($indice + 1) }} — {{ $amostra[$indice] ?? '' }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        @endforeach
                    </div>
                    <div class="mt-4">
                        <button class="btn btn-primary rounded-pill px-4" type="submit">Validar e visualizar</button>
                        <a class="btn btn-light rounded-pill px-4" href="{{ route('importacao.inicio', $tipo) }}">Cancelar</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
