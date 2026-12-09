<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\PaymentMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Linha do livro-caixa. Só nasce e muda por App\Services\Finance\CashBook: as linhas com origem (recebimento,
 * conta, prestador) acompanham a baixa e somem quando ela é desfeita; as avulsas ("sem vínculo") são digitadas.
 */
class CashEntry extends Model
{
    public const IN = 'entrada';

    public const OUT = 'saida';

    public const SOURCE_RECEIPT = 'recebimento';

    public const SOURCE_PAYABLE = 'conta';

    public const SOURCE_PROVIDER = 'prestador';

    /** Categoria => [rótulo, sentido em que pode ser usada no avulso (nulo = só automática)]. */
    public const CATEGORIES = [
        'recebimento' => ['Recebimento de cliente', self::IN],
        'saldo_anterior' => ['Recebimento de saldo anterior', self::IN],
        'aporte' => ['Aporte dos sócios', self::IN],
        'outras_entradas' => ['Outras entradas', self::IN],
        'pecas' => ['Peças e fornecedores', self::OUT],
        'compra_anterior' => ['Compra anterior à virada', self::OUT],
        'prestador' => ['Prestador de serviço', self::OUT],
        'folha' => ['Folha e pessoal', self::OUT],
        'fixo' => ['Contas fixas', self::OUT],
        'imposto' => ['Impostos', self::OUT],
        'socios' => ['Retirada dos sócios', self::OUT],
        'outros' => ['Outras saídas', self::OUT],
    ];

    protected $fillable = ['unit_id', 'entry_date', 'direction', 'amount_cents', 'category', 'method', 'description', 'source_type', 'source_id', 'notes', 'created_by'];

    protected function casts(): array
    {
        return ['entry_date' => DateOnly::class, 'amount_cents' => 'integer', 'method' => PaymentMethod::class];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isIn(): bool
    {
        return $this->direction === self::IN;
    }

    /** Lançamento avulso, sem conta nem recebimento por trás. */
    public function isLoose(): bool
    {
        return $this->source_type === null;
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category][0] ?? $this->category;
    }

    /** Valor com sinal: entrada soma, saída tira. */
    public function signedCents(): int
    {
        return $this->isIn() ? $this->amount_cents : -$this->amount_cents;
    }

    /** @return array<string, string> categorias que o lançamento avulso pode usar naquele sentido */
    public static function categoriesFor(string $direction): array
    {
        return collect(self::CATEGORIES)->filter(fn ($c) => $c[1] === $direction)->map(fn ($c) => $c[0])->all();
    }
}
