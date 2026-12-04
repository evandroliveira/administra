<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Fatura extends Model
{
    protected $table = 'faturas';

    protected $fillable = [
        'empresa_id',
        'assinatura_id',
        'external_id',
        'descricao',
        'valor',
        'vencimento',
        'pago_em',
        'status',
        'invoice_url',
        'checkout_url',
        'payload',
        'nota_fiscal_external_id',
        'status_nota_fiscal',
        'nota_fiscal_numero',
        'nota_fiscal_chave',
        'nota_fiscal_url_pdf',
        'nota_fiscal_url_xml',
        'nota_fiscal_mensagem',
        'nota_fiscal_payload',
        'nota_fiscal_emitida_em',
    ];

    protected $casts = [
        'valor' => 'decimal:2',
        'vencimento' => 'date',
        'pago_em' => 'datetime',
        'payload' => 'array',
        'nota_fiscal_payload' => 'array',
        'nota_fiscal_emitida_em' => 'datetime',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function assinatura(): BelongsTo
    {
        return $this->belongsTo(Assinatura::class);
    }

    public function eventosWebhook(): HasMany
    {
        return $this->hasMany(EventoWebhook::class);
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'pendente' => 'Pendente',
            'paga' => 'Paga',
            'atrasada' => 'Atrasada',
            'cancelada' => 'Cancelada',
            'estornada' => 'Estornada',
            default => ucfirst((string) $this->status),
        };
    }
}