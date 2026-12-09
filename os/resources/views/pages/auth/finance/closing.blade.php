<?php

use App\Livewire\Concerns\FinanceAccess;
use App\Livewire\Concerns\NavigatesMonths;
use App\Services\Finance\Closing;
use App\Services\Finance\Month;
use App\Support\Money;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Fechamento do mês: os relatórios que fecham a conta (compra → OS → recebimento → nota emitida). Cada linha
 * leva para a OS, a nota ou a conta em um toque. Custo real e margem por OS só o gestor vê.
 */
new #[Title('Fechamento')] class extends Component
{
    use FinanceAccess;
    use NavigatesMonths;

    protected function monthChanged(): void
    {
        unset($this->report);
    }

    #[Computed]
    public function report(): array
    {
        $month = $this->allMonths() ? Month::current() : $this->selectedMonth();
        [$from, $to] = Month::bounds($month);
        $closing = app(Closing::class);

        return [
            'label' => Month::label($month),
            'before_cutover' => Closing::cutover() !== null && $to < Closing::cutover(),
            'purchases' => $closing->purchasesByDestination($from, $to),
            'courtesies' => $closing->courtesies($from, $to),
            'paid' => $closing->paidWithoutInvoice($from, $to),
            'no_invoice' => $closing->deliveredWithoutInvoice($from, $to),
            'money' => $closing->receivedVsOpen($from, $to),
            // Custo e margem: só o gestor (o atendimento nem recebe os números).
            'orders' => $this->canSeeProfit() ? $closing->orders($from, $to) : null,
        ];
    }
};
?>

@php
    $money = fn (int $cents) => Money::brl($cents);
    $r = $this->report;
@endphp

<div class="space-y-4">
    <x-finance-nav />
    <div class="flex flex-wrap items-center gap-2">
        <h1 class="font-display font-extrabold text-3xl uppercase tracking-wide flex items-center gap-2 mr-auto">
            <span class="w-1 h-6 rounded bg-brand-600"></span>Fechamento
        </h1>
        <x-finance-month-nav :month="$month" />
    </div>

    @if (! Closing::cutover())
        <p class="rounded-lg bg-amber-50 dark:bg-amber-900/30 p-3 text-sm" data-test="sem-virada">A data de virada ainda não foi definida (Ajustes &gt; Regras). Sem ela, o fechamento conta tudo o que está lançado.</p>
    @elseif ($r['before_cutover'])
        <p class="rounded-lg bg-amber-50 dark:bg-amber-900/30 p-3 text-sm">{{ $r['label'] }} é anterior à data de virada ({{ \Carbon\CarbonImmutable::parse(Closing::cutover())->format('d/m/Y') }}): não entra no fechamento.</p>
    @endif

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-test="recebido-a-receber">
        <x-finance-tile label="Recebido no mês" :value="$money($r['money']['received'])" note="de OS (livro-caixa)" />
        <x-finance-tile label="Recebido de saldo anterior" :value="$money($r['money']['received_opening'])" note="OS antigas" />
        <x-finance-tile label="A receber hoje" :value="$money($r['money']['open'])" note="de OS do sistema" />
        <x-finance-tile label="Saldo anterior em aberto" :value="$money($r['money']['open_opening'])" note="OS antigas" />
    </div>

    <section class="{{ $cardClass }} p-4 space-y-2" data-test="comprado-por-destino">
        <h2 class="font-display font-bold text-xl uppercase tracking-wide">Comprado por destino · {{ $money($r['purchases']['total']) }}</h2>
        <p class="text-xs text-gray-500">Notas de compra emitidas no mês, pelo custo. "Sem destino" é peça que ainda falta apontar.</p>
        <div class="divide-y divide-gray-100 dark:divide-gray-700 text-sm">
            @foreach ($r['purchases']['rows'] as $row)
                <div class="flex justify-between gap-2 py-1.5">
                    @if ($row['key'] === 'sem_destino' && $row['cents'] > 0)
                        <a href="{{ route('finance.purchases.invoices', ['filtro' => 'sem_destino']) }}" wire:navigate class="text-red-700 dark:text-red-300 font-semibold underline">{{ $row['label'] }}</a>
                    @else
                        <span>{{ $row['label'] }}</span>
                    @endif
                    <span class="font-semibold">{{ $money($row['cents']) }}</span>
                </div>
            @endforeach
        </div>
    </section>

    <section class="{{ $cardClass }} p-4 space-y-2" data-test="cortesias">
        <h2 class="font-display font-bold text-xl uppercase tracking-wide">Cortesia e garantia · {{ $money($r['courtesies']['cents']) }}</h2>
        <p class="text-xs text-gray-500">"Comprado e não cobrado" que a oficina decidiu não cobrar no mês, pelo custo.</p>
        @forelse ($r['courtesies']['rows'] as $row)
            <div class="flex flex-wrap justify-between gap-2 text-sm py-1">
                <span class="min-w-0 break-words">
                    @if ($row['order']) <a href="{{ route('orders.show', $row['order']) }}" wire:navigate class="text-brand-700 dark:text-brand-300 underline">{{ $row['order']->label() }}</a> · @endif
                    {{ $row['description'] }} · {{ $row['decision'] }}{{ $row['reason'] ? ': '.$row['reason'] : '' }}
                </span>
                <span class="font-semibold">{{ $money($row['cents']) }}</span>
            </div>
        @empty
            <p class="text-sm text-gray-500">Nenhuma no mês.</p>
        @endforelse
    </section>

    <section class="{{ $cardClass }} p-4 space-y-2" data-test="pagas-sem-nota">
        <h2 class="font-display font-bold text-xl uppercase tracking-wide">Contas de peça pagas sem nota · {{ $money($r['paid']['cents']) }}</h2>
        <p class="text-xs text-gray-500">Conta de fornecedor paga no mês sem boleto ligado a uma nota de compra. Conta fixa (aluguel, folha) e compra anterior à virada não entram.</p>
        @forelse ($r['paid']['rows'] as $payable)
            <a href="{{ route('finance.payables', ['situacao' => 'pago', 'abrir' => $payable->id, 'mes' => 'todos']) }}" wire:navigate class="flex flex-wrap justify-between gap-2 text-sm py-1 hover:underline">
                <span class="min-w-0 break-words">{{ $payable->paid_on->format('d/m') }} · {{ $payable->supplier?->name ?? 'Sem fornecedor' }}{{ $payable->document_number ? ' · doc. '.$payable->document_number : '' }}</span>
                <span class="font-semibold">{{ $money($payable->amount_cents) }}</span>
            </a>
        @empty
            <p class="text-sm text-gray-500">Nenhuma no mês.</p>
        @endforelse
    </section>

    <section class="{{ $cardClass }} p-4 space-y-2" data-test="os-sem-nota">
        <h2 class="font-display font-bold text-xl uppercase tracking-wide">OS entregues sem nota emitida · {{ $r['no_invoice']->count() }}</h2>
        @forelse ($r['no_invoice'] as $order)
            <a href="{{ route('orders.show', $order) }}" wire:navigate class="flex flex-wrap justify-between gap-2 text-sm py-1 hover:underline">
                <span class="min-w-0 break-words">{{ $order->delivered_at?->format('d/m') }} · {{ $order->label() }} · {{ $order->vehicle?->plateFormatted() }} · {{ $order->customer?->name }}</span>
                <span class="text-amber-700 dark:text-amber-300 font-semibold">sem nota</span>
            </a>
        @empty
            <p class="text-sm text-gray-500">Todas as OS entregues no mês têm nota registrada.</p>
        @endforelse
    </section>

    @if ($r['orders'] !== null)
        <section class="{{ $cardClass }} p-4 space-y-2" data-test="custo-por-os">
            <h2 class="font-display font-bold text-xl uppercase tracking-wide">Custo real por OS</h2>
            <p class="text-xs text-gray-500">OS entregues no mês. Custo = compras apontadas para a OS + insumos pelo custo de referência do catálogo. Só o gestor vê.</p>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-xs text-gray-500">
                        <tr><th class="py-1 pr-2">OS</th><th class="pr-2 text-right">Compras</th><th class="pr-2 text-right">Insumos</th><th class="pr-2 text-right">Cobrado</th><th class="pr-2 text-right">Margem</th><th>Nota</th></tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                        @forelse ($r['orders'] as $row)
                            <tr wire:key="fo-{{ $row['order']->id }}">
                                <td class="py-1.5 pr-2"><a href="{{ route('orders.show', $row['order']) }}" wire:navigate class="text-brand-700 dark:text-brand-300 underline">{{ $row['order']->label() }}</a> <span class="text-gray-500">{{ $row['order']->vehicle?->plateFormatted() }}</span></td>
                                <td class="pr-2 text-right">{{ $money($row['purchases']) }}</td>
                                <td class="pr-2 text-right">{{ $money($row['supplies']) }}</td>
                                <td class="pr-2 text-right">{{ $money($row['charged']) }}</td>
                                <td @class(['pr-2 text-right font-semibold', 'text-red-600' => $row['margin'] < 0])>{{ $money($row['margin']) }}</td>
                                <td>{{ $row['invoiced'] ? 'emitida' : 'sem nota' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-2 text-gray-500">Nenhuma OS entregue no mês.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
