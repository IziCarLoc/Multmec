<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Link do orçamento para o cliente (sem login). O token fica cifrado (para copiar de novo) e a busca é pelo
 * SHA-256 dele. Abrir o link (inclusive a prévia do WhatsApp) não muda nada: só o botão grava a resposta.
 */
class PublicLink extends Model
{
    protected $fillable = [
        'budget_id',
        'token_hash',
        'token',
        'expires_at',
        'used_at',
        'revoked_at',
        'last_viewed_at',
        'views',
        'created_by',
        'sent_to_phone',
        'revoked_by',
    ];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_viewed_at' => 'datetime',
            'views' => 'integer',
        ];
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }

    /** Aberturas do link, a mais recente primeiro. */
    public function visits(): HasMany
    {
        return $this->hasMany(PublicLinkView::class)->latest('id');
    }

    /**
     * Situação para a tela do atendimento: aprovado, recusado, cancelado, vencido, visualizado ou enviado.
     *
     * @return array{key: string, label: string}
     */
    public function status(): array
    {
        $decided = $this->used_at !== null ? $this->budget?->status : null;

        return match (true) {
            $decided === Budget::STATUS_APPROVED => ['key' => 'aprovado', 'label' => 'Aprovado pelo link em '.$this->used_at->format('d/m H:i')],
            $decided === Budget::STATUS_REFUSED => ['key' => 'recusado', 'label' => 'Recusado pelo link em '.$this->used_at->format('d/m H:i')],
            $this->used_at !== null => ['key' => 'respondido', 'label' => 'Respondido em '.$this->used_at->format('d/m H:i')],
            $this->revoked_at !== null => ['key' => 'cancelado', 'label' => 'Link cancelado em '.$this->revoked_at->format('d/m H:i')],
            $this->expires_at->isPast() => ['key' => 'vencido', 'label' => 'Link vencido em '.$this->expires_at->format('d/m')],
            $this->last_viewed_at !== null => ['key' => 'visualizado', 'label' => 'Visualizado em '.$this->last_viewed_at->format('d/m H:i').' ('.$this->views.'x)'],
            default => ['key' => 'enviado', 'label' => 'Enviado em '.$this->created_at->format('d/m H:i').', ainda não aberto'],
        };
    }

    public function url(): string
    {
        return route('budget.public', $this->token);
    }

    /**
     * Ainda mostra fotos e PDF ao cliente: o link que respondeu continua valendo para isso; o cancelado pela
     * oficina (ou trocado por outro) não mostra mais nada.
     */
    public function servesCustomer(): bool
    {
        return $this->used_at !== null || $this->revoked_at === null;
    }

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->revoked_at === null && $this->expires_at->isFuture();
    }
}
