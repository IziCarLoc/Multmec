<?php

use App\Enums\PaymentMethod;
use App\Livewire\Concerns\FinanceAccess;
use App\Livewire\Concerns\NavigatesMonths;
use App\Livewire\Concerns\RunsDomainActions;
use App\Models\CashEntry;
use App\Services\Finance\CashBook;
use App\Services\Finance\MoneyRules;
use App\Services\Finance\Month;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * Caixa (livro-caixa): tudo o que entrou e saiu, na data em que aconteceu. Recebimento de cliente, conta paga e
 * prestador pago aparecem sozinhos; o que não tem conta lançada entra como avulso ("sem vínculo").
 */
new #[Title('Caixa')] class extends Component
{
    use FinanceAccess;
    use NavigatesMonths;
    use RunsDomainActions;

    #[Url(as: 'sentido', except: '')]
    public string $direction = '';

    #[Url(as: 'categoria', except: '')]
    public string $category = '';

    public bool $adding = false;

    /** @var array<string, mixed> */
    public array $form = [];

    protected function monthChanged(): void
    {
        unset($this->movement, $this->balance);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['direction', 'category'], true)) {
            unset($this->movement);
        }

        // Trocar entre entrada e saída no avulso muda a lista de categorias.
        if ($property === 'form.direction') {
            $this->form['category'] = '';
        }
    }

    /** @return array{0: string, 1: string} primeiro e último dia do que está na tela */
    private function range(): array
    {
        return $this->allMonths() ? ['2000-01-01', today()->toDateString()] : Month::bounds($this->selectedMonth());
    }

    #[Computed]
    public function movement(): array
    {
        [$from, $to] = $this->range();

        return app(CashBook::class)->period($from, $to, $this->direction ?: null, $this->category ?: null);
    }

    /** Saldo no fim do período da tela (ou hoje, se o período ainda não acabou). */
    #[Computed]
    public function balance(): array
    {
        $rules = app(MoneyRules::class)->values();
        $until = min($this->range()[1], today()->toDateString());

        return app(CashBook::class)->balance($rules['cash_opening_date'], $rules['cash_opening_cents'], $until) + ['until' => $until];
    }

    public function add(string $direction = CashEntry::OUT): void
    {
        $this->resetValidation();
        $this->form = ['direction' => $direction === CashEntry::IN ? CashEntry::IN : CashEntry::OUT, 'entry_date' => today()->toDateString(), 'amount' => '', 'category' => '', 'method' => '', 'description' => ''];
        $this->adding = true;
    }

    public function close(): void
    {
        $this->adding = false;
    }

    public function save(CashBook $book): void
    {
        $this->resetErrorBag();

        if ($this->attempt(fn () => $book->addLoose(['amount' => (string) ($this->form['amount'] ?? '')] + $this->form, auth()->user()), 'form')) {
            $this->adding = false;
            unset($this->movement, $this->balance);
            $this->dispatch('toast', message: 'Lançamento gravado no caixa.', type: 'success');
        }
    }

    public function setMethod(int $id, string $method, CashBook $book): void
    {
        if ($this->attempt(fn () => $book->setMethod(CashEntry::findOrFail($id), $method, auth()->user()))) {
            unset($this->movement);
        }
    }

    public function remove(int $id, CashBook $book): void
    {
        if ($this->attempt(fn () => $book->deleteLoose(CashEntry::findOrFail($id), auth()->user()))) {
            unset($this->movement, $this->balance);
            $this->dispatch('toast', message: 'Lançamento apagado.', type: 'success');
        }
    }
};
?>

@php
    $pill = 'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold whitespace-nowrap';
    $movement = $this->movement;
    $balance = $this->balance;
    $days = $movement['entries']->groupBy(fn (CashEntry $e) => $e->entry_date->toDateString());
    $sources = [CashEntry::SOURCE_RECEIPT => ['A receber', 'finance.receivables'], CashEntry::SOURCE_PAYABLE => ['A pagar', 'finance.payables'], CashEntry::SOURCE_PROVIDER => ['Prestadores', 'finance.providers']];
@endphp
<div class="space-y-4">
    <x-finance-nav />

    <div class="flex flex-wrap items-center gap-2">
        <h1 class="font-display font-extrabold text-3xl uppercase tracking-wide flex items-center gap-2 mr-auto">
            <span class="w-1 h-6 rounded bg-brand-600"></span>Caixa
        </h1>
        <button type="button" wire:click="add('entrada')" class="{{ $btnSecondary }}" data-test="nova-entrada"><i class="fas fa-arrow-down text-emerald-600"></i> Entrada avulsa</button>
        <button type="button" wire:click="add('saida')" class="{{ $btnPrimary }}" data-test="nova-saida"><i class="fas fa-arrow-up"></i> Saída avulsa</button>
    </div>
    <p class="text-sm text-gray-600 dark:text-gray-300">Tudo o que entrou e saiu, no dia em que aconteceu. Recebimento de cliente, conta paga e prestador pago aparecem aqui sozinhos. O que não tem conta lançada (uma compra no balcão, uma retirada) entra como avulso.</p>

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-2">
        <x-finance-tile label="Entradas" :value="$money($movement['in'])" note="no período" tone="good" />
        <x-finance-tile label="Saídas" :value="$money($movement['out'])" note="no período" tone="bad" />
        <x-finance-tile label="Resultado" :value="$money($movement['in'] - $movement['out'])" note="entradas menos saídas" :tone="$movement['in'] - $movement['out'] < 0 ? 'bad' : 'plain'" />
        @if ($balance['configured'])
            <x-finance-tile label="Saldo do caixa" :value="$money($balance['balance'])" :note="'em '.\Carbon\CarbonImmutable::parse($balance['until'])->format('d/m/Y')" :tone="$balance['balance'] < 0 ? 'bad' : 'plain'" data-test="saldo-caixa" />
        @else
            <x-finance-tile label="Saldo do caixa" value="—" note="falta o saldo inicial" data-test="saldo-caixa" />
        @endif
    </div>
    @unless ($balance['configured'])
        <p class="text-sm text-amber-700 dark:text-amber-300" data-test="sem-saldo-inicial"><i class="fas fa-circle-info"></i> Para o sistema mostrar o saldo, o gestor informa quanto havia no caixa num dia, em Financeiro > Meta do mês > Regras do dinheiro.</p>
    @endunless

    <div class="flex flex-wrap items-center gap-2">
        <x-finance-month-nav :month="$month" />
        <select wire:model.live="direction" class="{{ $inputClass }} sm:w-40" aria-label="Sentido" data-test="filtro-sentido">
            <option value="">Entradas e saídas</option>
            <option value="entrada">Só entradas</option>
            <option value="saida">Só saídas</option>
        </select>
        <select wire:model.live="category" class="{{ $inputClass }} sm:w-56" aria-label="Categoria" data-test="filtro-categoria">
            <option value="">Todas as categorias</option>
            @foreach (CashEntry::CATEGORIES as $value => $info)
                <option value="{{ $value }}">{{ $info[0] }}</option>
            @endforeach
        </select>
    </div>

    @forelse ($days as $day => $entries)
        <section class="{{ $cardClass }} overflow-hidden" wire:key="dia-{{ $day }}">
            <header class="flex items-baseline gap-2 px-4 py-2 bg-gray-50 dark:bg-gray-900/40 text-sm">
                <h2 class="font-semibold mr-auto">{{ \Carbon\CarbonImmutable::parse($day)->translatedFormat('d/m/Y · l') }}</h2>
                <span class="text-gray-600 dark:text-gray-300">{{ $money($entries->sum(fn (CashEntry $e) => $e->signedCents())) }}</span>
            </header>
            <div class="divide-y divide-gray-100 dark:divide-gray-700">
                @foreach ($entries as $entry)
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2 text-sm" wire:key="cx-{{ $entry->id }}" data-test="linha-caixa">
                        <div class="flex-1 min-w-[12rem]">
                            <p class="font-semibold">{{ $entry->description }}</p>
                            <p class="text-xs text-gray-500">
                                {{ $entry->categoryLabel() }}
                                @if ($entry->isLoose())
                                    · <span class="{{ $pill }} bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200">sem vínculo</span>{{ $entry->creator ? ' · '.$entry->creator->short_name : '' }}
                                @elseif (isset($sources[$entry->source_type]))
                                    · <a href="{{ route($sources[$entry->source_type][1]) }}" wire:navigate class="text-brand-600 hover:underline">{{ $sources[$entry->source_type][0] }}</a>
                                @endif
                            </p>
                        </div>
                        <select wire:change="setMethod({{ $entry->id }}, $event.target.value)" class="rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-700 text-sm min-h-11 px-2" aria-label="Forma de pagamento" data-test="forma-{{ $entry->id }}">
                            <option value="" @selected($entry->method === null)>Forma…</option>
                            @foreach (PaymentMethod::options() as $value => $label)
                                <option value="{{ $value }}" @selected($entry->method?->value === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <span class="w-28 text-right font-semibold whitespace-nowrap {{ $entry->isIn() ? 'text-emerald-700 dark:text-emerald-300' : 'text-red-700 dark:text-red-300' }}">{{ $entry->isIn() ? '+' : '−' }} {{ $money($entry->amount_cents) }}</span>
                        @if ($entry->isLoose() && auth()->user()->can('gestor'))
                            <button type="button" wire:click="remove({{ $entry->id }})" wire:confirm="Apagar este lançamento do caixa?" class="min-h-11 min-w-11 text-gray-400 hover:text-red-600" aria-label="Apagar lançamento" data-test="apagar-{{ $entry->id }}"><i class="fas fa-trash"></i></button>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @empty
        <p class="{{ $cardClass }} p-6 text-center text-gray-600 dark:text-gray-300">Nenhum movimento neste período.</p>
    @endforelse

    @if ($adding)
        @php
            $isIn = ($form['direction'] ?? '') === CashEntry::IN;
        @endphp
        <x-modal close="close" form="save" size="lg" scroll data-test="janela-caixa">
            <h2 class="font-display font-bold text-xl uppercase">{{ $isIn ? 'Entrada avulsa' : 'Saída avulsa' }}</h2>
            <p class="text-sm text-gray-600 dark:text-gray-300">Só para o que não tem conta lançada. Boleto, conta fixa, prestador e recebimento de cliente se baixam na tela deles e vêm para cá sozinhos.</p>
            @error('form') <p class="text-sm text-red-600" data-test="erro-form">{{ $message }}</p> @enderror
            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label class="{{ $labelClass }}" for="cx-sentido">Entrou ou saiu</label>
                    <select id="cx-sentido" wire:model.live="form.direction" class="{{ $inputClass }}">
                        <option value="saida">Saiu do caixa</option>
                        <option value="entrada">Entrou no caixa</option>
                    </select>
                </div>
                <div>
                    <label class="{{ $labelClass }}" for="cx-data">Data</label>
                    <input id="cx-data" type="date" wire:model="form.entry_date" max="{{ today()->toDateString() }}" class="{{ $inputClass }}">
                </div>
                <div>
                    <label class="{{ $labelClass }}" for="cx-valor">Valor (R$)</label>
                    <input id="cx-valor" type="text" inputmode="decimal" wire:model="form.amount" placeholder="0,00" class="{{ $inputClass }} font-semibold" data-test="caixa-valor">
                </div>
                <div>
                    <label class="{{ $labelClass }}" for="cx-forma">Forma</label>
                    <select id="cx-forma" wire:model="form.method" class="{{ $inputClass }}">
                        <option value="">Não informada</option>
                        @foreach (PaymentMethod::options() as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="sm:col-span-2">
                    <label class="{{ $labelClass }}" for="cx-categoria">Categoria</label>
                    <select id="cx-categoria" wire:model="form.category" class="{{ $inputClass }}" data-test="caixa-categoria">
                        <option value="">Escolha…</option>
                        @foreach (CashEntry::categoriesFor($isIn ? CashEntry::IN : CashEntry::OUT) as $value => $label)
                            @continue(in_array($value, ['recebimento', 'saldo_anterior', 'prestador'], true))
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="sm:col-span-2">
                    <label class="{{ $labelClass }}" for="cx-desc">O que foi e para quem</label>
                    <input id="cx-desc" type="text" wire:model="form.description" maxlength="255" placeholder="Ex.: Parafusos na ferragem do bairro" class="{{ $inputClass }}" data-test="caixa-descricao">
                </div>
            </div>
            <div class="flex flex-wrap justify-end gap-2">
                <button type="button" wire:click="close" class="{{ $btnSecondary }}">Cancelar</button>
                <button type="submit" class="{{ $btnPrimary }}" data-test="salvar-caixa"><i class="fas fa-check"></i> Gravar</button>
            </div>
        </x-modal>
    @endif
</div>
