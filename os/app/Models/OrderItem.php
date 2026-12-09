<?php

namespace App\Models;

use App\Enums\PartOrigin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Peça ou serviço da OS. Só se cria e muda por App\Services\Items\OrderItems (perfil, etapa e auditoria).
 * Custo e preço nunca aparecem para o mecânico.
 */
class OrderItem extends Model
{
    protected $table = 'os_items';

    public const KIND_PART = 'peca';

    public const KIND_SERVICE = 'servico';

    public const PRIORITIES = ['necessario' => 'Necessário', 'recomendado' => 'Recomendado'];

    public const APPROVED = 'aprovado';

    public const REFUSED = 'recusado';

    protected $fillable = [
        'service_order_id',
        'kind',
        'description',
        'quantity',
        'unit',
        'priority',
        'hours',
        'part_code',
        'preferred_brand',
        'accepted_brands',
        'quote_detail',
        'needs_quote',
        'origin',
        'supplier_id',
        'supply_item_id',
        'cost_cents',
        'cost_from_invoice',
        'price_cents',
        'budget_id',
        'approval',
        'received_at',
        'received_by',
        'not_used',
        'brand',
        'lead_time',
        'requires_photos',
        'is_supply',
        'is_materials_fee',
        'needs_pricing',
        'within_supplies_limit',
        'charge_decision',
        'charge_reason',
        'charge_decided_by',
        'charge_decided_at',
        'mechanic_id',
        'created_by',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'hours' => 'decimal:2',
            'needs_quote' => 'boolean',
            'origin' => PartOrigin::class,
            'cost_cents' => 'integer',
            'cost_from_invoice' => 'boolean',
            'price_cents' => 'integer',
            'requires_photos' => 'boolean',
            'is_supply' => 'boolean',
            'is_materials_fee' => 'boolean',
            'needs_pricing' => 'boolean',
            'within_supplies_limit' => 'boolean',
            'position' => 'integer',
            'received_at' => 'datetime',
            'not_used' => 'boolean',
            'charge_decided_at' => 'datetime',
        ];
    }

    public function serviceOrder(): BelongsTo
    {
        return $this->belongsTo(ServiceOrder::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function supplyItem(): BelongsTo
    {
        return $this->belongsTo(SupplyItem::class);
    }

    public function mechanic(): BelongsTo
    {
        return $this->belongsTo(User::class, 'mechanic_id');
    }

    /** Fotos da peça (velha e nova), as que valem (não refeitas). */
    public function media(): HasMany
    {
        return $this->hasMany(Media::class, 'os_item_id')->whereNull('replaced_at');
    }

    public function isApproved(): bool
    {
        return $this->approval === self::APPROVED;
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }

    public function quoteResponses(): HasMany
    {
        return $this->hasMany(QuoteResponse::class, 'os_item_id');
    }

    public function isPart(): bool
    {
        return $this->kind === self::KIND_PART;
    }

    public function isService(): bool
    {
        return $this->kind === self::KIND_SERVICE;
    }

    /** Peça que vai para a cotação (não é do cliente nem do estoque). */
    public function toQuote(): bool
    {
        return $this->isPart() && $this->needs_quote && ! ($this->origin?->skipsQuote() ?? false);
    }

    /** Já está num orçamento enviado: não muda mais (o gestor volta a etapa para refazer). */
    public function isFrozen(): bool
    {
        return $this->budget_id !== null;
    }

    /** Valor da linha ao cliente: preço unitário × quantidade, em centavos. */
    public function lineTotalCents(): ?int
    {
        return $this->price_cents === null ? null : (int) round($this->price_cents * (float) $this->quantity);
    }

    /** Custo da linha (peça: custo unitário do vencedor × quantidade; serviço: o custo do prestador). */
    public function lineCostCents(): ?int
    {
        if ($this->cost_cents === null) {
            return null;
        }

        return $this->isPart() ? (int) round($this->cost_cents * (float) $this->quantity) : $this->cost_cents;
    }

    public function approvalLabel(): ?string
    {
        return match ($this->approval) {
            self::APPROVED => 'Aprovado',
            self::REFUSED => 'Recusado pelo cliente',
            default => $this->budget_id ? 'Aguardando aceite' : null,
        };
    }

    /** "2 un" / "1,5 h": quantidade sem casas desnecessárias. */
    public function quantityLabel(): string
    {
        $value = rtrim(rtrim(number_format((float) $this->quantity, 2, ',', ''), '0'), ',');

        return $value.($this->isPart() ? ' '.($this->unit ?: 'un') : 'x');
    }

    public function hoursLabel(): ?string
    {
        return $this->hours === null ? null : rtrim(rtrim(number_format((float) $this->hours, 2, ',', ''), '0'), ',').' h';
    }
}
