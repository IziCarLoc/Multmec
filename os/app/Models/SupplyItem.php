<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Item do catálogo de insumos (Ajustes > Insumos). Só muda por App\Services\Items\Supplies.
 * Preço e custo nunca aparecem para o mecânico.
 */
class SupplyItem extends Model
{
    protected $attributes = ['unit' => 'un', 'needs_review' => false, 'active' => true, 'uses' => 0];

    protected $fillable = [
        'description',
        'unit',
        'price_cents',
        'cost_cents',
        'needs_review',
        'active',
        'uses',
    ];

    protected function casts(): array
    {
        return [
            'price_cents' => 'integer',
            'cost_cents' => 'integer',
            'needs_review' => 'boolean',
            'active' => 'boolean',
            'uses' => 'integer',
        ];
    }
}
