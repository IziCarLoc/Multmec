<?php

use App\Livewire\Concerns\RunsDomainActions;
use App\Models\Budget;
use App\Models\PublicLink;
use App\Services\Budgets\Budgets;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Orçamento para o cliente, pelo link (sem login). Abrir não muda nada (a prévia do WhatsApp também abre o
 * link): só o botão grava a resposta, com nome, CPF, IP, aparelho e a hora do servidor. Uma resposta só.
 */
new #[Layout('layouts.guest')] #[Title('Orçamento')] class extends Component
{
    use RunsDomainActions;

    #[Locked]
    public string $token = '';

    /** Quer ficar com as peças trocadas? "sim", "nao" ou vazio (ainda não respondeu). */
    public string $replacedParts = '';

    public bool $nonOriginal = false;

    /** "Li e aprovo": sem marcar, não assina. */
    public bool $agreed = false;

    public string $signerName = '';

    public string $signerDocument = '';

    public bool $refusing = false;

    public string $reason = '';

    public ?string $answered = null;

    public function mount(string $token, Budgets $budgets): void
    {
        $this->token = $token;
        $link = $this->link();
        abort_unless($link, 404);

        $budgets->viewed($link, request()->ip(), request()->userAgent());
    }

    private function link(): ?PublicLink
    {
        return app(Budgets::class)->findLink($this->token);
    }

    /** Limite de tentativas de resposta por aparelho (o limite da rota só vale para abrir a página). */
    private function throttle(): void
    {
        $key = 'orcamento-resposta:'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw new \DomainException('Muitas tentativas seguidas. Espere um minuto e tente de novo.');
        }

        RateLimiter::hit($key, 60);
    }

    /**
     * @param  ?string  $signature  assinatura desenhada (PNG do quadro)
     * @param  ?array{status?: string, lat?: float, lng?: float, accuracy?: float}  $geo  localização, se o cliente permitiu
     */
    public function approve(Budgets $budgets, ?string $signature = null, ?array $geo = null): void
    {
        $link = $this->link();
        abort_unless($link, 404);

        $done = $this->attempt(fn () => $this->throttle() ?? $this->mustAgree() ?? $budgets->answerByLink($link, true, [
            'non_original' => $this->nonOriginal,
            'replaced_parts' => $this->replacedParts === '' ? null : $this->replacedParts === 'sim',
            'signer_name' => $this->signerName,
            'signer_document' => $this->signerDocument,
            'signature' => $signature,
            'geo' => $geo,
        ], request()->ip(), request()->userAgent()), 'signerName');

        if ($done) {
            $this->answered = 'aprovado';
        }
    }

    private function mustAgree(): void
    {
        if (! $this->agreed) {
            throw new \DomainException('Marque "Li e aprovo este orçamento" para assinar.');
        }
    }

    public function refuse(Budgets $budgets): void
    {
        $link = $this->link();
        abort_unless($link, 404);

        $done = $this->attempt(fn () => $this->throttle() ?? $budgets->answerByLink($link, false, [
            'reason' => $this->reason,
            'signer_name' => $this->signerName,
            'signer_document' => $this->signerDocument,
        ], request()->ip(), request()->userAgent()), 'reason');

        if ($done) {
            $this->answered = 'recusado';
        }
    }
};
?>

@php
    $link = $this->link();
    $budget = $link->budget;
    $s = $budget->snapshot;
    $open = $link->isUsable() && $budget->isPending() && $answered === null;
    $items = collect($s['itens']);
    $needsAuthorization = $items->contains(fn ($i) => $i['nao_original']);
    $hasParts = $items->contains('tipo', 'peca');
    $media = collect($s['midias'] ?? []);
    $mediaUrl = fn (array $m, string $variant = 'foto') => route('budget.public.media', ['token' => $token, 'media' => $m['id'], 'variant' => $variant]);
    $addendum = $budget->isAddendum();
    $newTotal = $addendum && isset($s['novo_total']) ? (int) $s['novo_total'] : null;
    $geoText = trim((string) \App\Support\Settings::text('link_geo'));
    $geoRequired = (bool) \App\Support\Settings::get('link_geo_required');
    $talk = app(Budgets::class)->workshopWhatsapp($budget->serviceOrder, 'Olá! Tenho uma dúvida sobre o '.mb_strtolower($budget->title()).' da '.$s['os'].'.');
@endphp

<div class="min-h-screen bg-gray-100 dark:bg-gray-900 px-4 py-6">
    <div class="mx-auto max-w-2xl space-y-4">
        <div class="flex items-center gap-3 text-white">
            <img src="{{ asset('images/logo.png') }}" alt="" class="size-12 rounded-full bg-white">
            <div>
                <p class="font-display font-extrabold text-2xl uppercase tracking-wide leading-none text-gray-900 dark:text-white">{{ $s['oficina']['nome'] }}</p>
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ $budget->title() }} · {{ $s['os'] }}</p>
            </div>
        </div>

        <div class="{{ $cardClass }} p-4 space-y-1">
            <p class="text-lg font-semibold">{{ $s['veiculo']['descricao'] }} · placa {{ $s['veiculo']['placa'] }}</p>
            <p class="text-sm text-gray-600 dark:text-gray-300">Cliente: {{ $s['cliente'] }}</p>
            @if ($s['diagnostico'])
                <p class="text-sm pt-2"><strong>Diagnóstico:</strong> {{ $s['diagnostico'] }}</p>
            @endif
        </div>

        @if ($answered === 'aprovado' || ($budget->status === Budget::STATUS_APPROVED && $answered === null))
            <div class="rounded-xl border border-emerald-300 bg-emerald-50 dark:bg-emerald-900/30 p-4 text-emerald-900 dark:text-emerald-100" data-test="respondido">
                <p class="font-semibold"><i class="fas fa-circle-check"></i> {{ $addendum ? 'Adendo aprovado' : 'Orçamento aprovado' }}{{ $budget->decided_at ? ' em '.$budget->decided_at->format('d/m/Y H:i') : '' }}. Obrigado!</p>
                <p class="text-sm">A oficina já foi avisada e segue com o serviço aprovado.</p>
                @if ($link->used_at)
                    <a href="{{ route('budget.public.signed', $token) }}" target="_blank" rel="noopener" class="{{ $btnSecondary }} mt-3" data-test="baixar-assinado"><i class="fas fa-file-pdf"></i> Baixar o {{ $addendum ? 'adendo' : 'orçamento' }} assinado (PDF)</a>
                @endif
            </div>
        @elseif ($answered === 'recusado' || $budget->status === Budget::STATUS_REFUSED)
            <div class="rounded-xl border border-gray-300 bg-white dark:bg-gray-800 p-4" data-test="respondido">
                <p class="font-semibold">{{ $addendum ? 'Resposta registrada: você não aprovou este adendo. A oficina segue só com o que já estava aprovado.' : 'Resposta registrada: orçamento recusado. A oficina vai entrar em contato para combinar a retirada do carro.' }}</p>
            </div>
        @elseif (! $open)
            <div class="rounded-xl border border-amber-300 bg-amber-50 dark:bg-amber-900/30 p-4" data-test="link-encerrado">
                <p class="font-semibold">Este link não vale mais{{ $link->expires_at->isPast() ? ' (a validade do orçamento venceu)' : '' }}. Fale com a oficina{{ $s['oficina']['telefone'] ? ' pelo '.$s['oficina']['telefone'] : '' }}.</p>
            </div>
        @endif

        @if ($addendum)
            <div class="rounded-xl border border-brand-200 bg-brand-50 dark:bg-brand-900/30 dark:border-brand-800 p-4 text-sm" data-test="aviso-adendo">
                <p class="font-semibold">Durante o serviço encontramos mais um item.</p>
                <p>O que você já aprovou continua valendo. Abaixo está só o que é novo e precisa da sua resposta.</p>
            </div>
        @endif

        @if ($media->isNotEmpty())
            <div class="{{ $cardClass }} p-4 space-y-3" data-test="o-que-encontramos">
                <h2 class="font-display font-bold text-xl uppercase tracking-wide">{{ $addendum ? 'O que encontramos agora' : 'O que encontramos' }}</h2>
                <div class="grid grid-cols-2 gap-2">
                    @foreach ($media as $m)
                        <figure class="{{ $m['tipo'] === 'video' ? 'col-span-2' : '' }} space-y-1" wire:key="m-{{ $m['id'] }}">
                            @if ($m['tipo'] === 'video')
                                <video controls playsinline preload="metadata" src="{{ $mediaUrl($m) }}" class="w-full max-h-[60vh] rounded-lg bg-black"></video>
                            @else
                                <a href="{{ $mediaUrl($m) }}" target="_blank" rel="noopener"><img src="{{ $mediaUrl($m, 'mini') }}" alt="" class="w-full aspect-[4/3] object-cover rounded-lg bg-gray-100 dark:bg-gray-900" loading="lazy"></a>
                            @endif
                            @if ($m['item'] && ($about = $items->firstWhere('id', $m['item'])))
                                <figcaption class="text-xs text-gray-600 dark:text-gray-300">{{ $about['descricao'] }}</figcaption>
                            @elseif ($m['legenda'])
                                <figcaption class="text-xs text-gray-600 dark:text-gray-300">{{ $m['legenda'] }}</figcaption>
                            @endif
                        </figure>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="{{ $cardClass }} divide-y divide-gray-100 dark:divide-gray-700">
            @foreach (['necessario' => 'Necessário', 'recomendado' => 'Recomendado'] as $priority => $title)
                @continue($items->where('prioridade', $priority)->isEmpty())
                <div class="p-4 space-y-3" data-test="grupo-{{ $priority }}">
                    <h2 class="font-display font-bold text-lg uppercase tracking-wide {{ $priority === 'recomendado' ? 'text-amber-700 dark:text-amber-300' : '' }}">{{ $title }}</h2>
                    @foreach ($items->where('prioridade', $priority) as $item)
                        <div class="flex items-start gap-3" wire:key="i-{{ $item['id'] }}">
                            <span class="flex-1 min-w-0">
                                <span class="font-semibold">{{ $item['descricao'] }}</span>
                                <span class="block text-xs text-gray-500">
                                    {{ $item['tipo'] === 'peca' ? 'Peça · '.Budgets::quantity($item['quantidade']).' un' : 'Serviço' }}
                                    @if ($item['origem']) · {{ $item['origem'] }} @endif
                                    @if ($item['marca']) · {{ $item['marca'] }} @endif
                                </span>
                            </span>
                            <span class="font-semibold whitespace-nowrap">{{ Money::brl($item['total']) }}</span>
                        </div>
                    @endforeach
                </div>
            @endforeach
            <div class="p-4 space-y-1 text-sm">
                <div class="flex justify-between"><span>Peças</span><span>{{ Money::brl($s['pecas']) }}</span></div>
                <div class="flex justify-between"><span>Mão de obra</span><span>{{ Money::brl($s['mao_de_obra']) }}</span></div>
                <div class="flex justify-between text-lg font-bold"><span>{{ $addendum ? 'Total deste adendo' : 'Total' }}</span><span>{{ Money::brl($s['total']) }}</span></div>
                @if ($newTotal !== null)
                    <div class="flex justify-between pt-2 text-gray-600 dark:text-gray-300" data-test="ja-aprovado"><span>Já aprovado antes</span><span>{{ Money::brl((int) $s['aprovado_antes']) }}</span></div>
                    <div class="flex justify-between text-lg font-bold" data-test="novo-total"><span>Novo total da OS</span><span>{{ Money::brl($newTotal) }}</span></div>
                @endif
            </div>
        </div>

        <div class="{{ $cardClass }} p-4 text-sm space-y-1">
            <p><strong>Pagamento:</strong> {{ $s['pagamento'] ?: 'a combinar' }}</p>
            <p><strong>Previsão de entrega:</strong> {{ $s['previsao'] ? CarbonImmutable::parse($s['previsao'])->format('d/m/Y') : 'a combinar' }}</p>
            <p><strong>Validade:</strong> até {{ $link->expires_at->format('d/m/Y') }}</p>
            @if ($s['observacoes']) <p><strong>Observações:</strong> {{ $s['observacoes'] }}</p> @endif
            @if (\App\Services\Budgets\Budgets::suppliesText($s['miudos'] ?? null)) <p data-test="miudos-orcamento"><strong>Insumos:</strong> {!! nl2br(e(\App\Services\Budgets\Budgets::suppliesText($s['miudos']))) !!}</p> @endif
            <details class="pt-2">
                <summary class="cursor-pointer text-brand-600">Garantia e autorização</summary>
                <p class="mt-2 whitespace-pre-line text-xs text-gray-700 dark:text-gray-200">{{ $s['garantia'] }}</p>
                <p class="mt-2 whitespace-pre-line text-xs text-gray-700 dark:text-gray-200">{{ $s['texto_aceite'] }}</p>
            </details>
        </div>

        @if ($open)
            <div class="{{ $cardClass }} p-4 space-y-3" data-test="responder">
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="{{ $labelClass }}" for="signerName">Seu nome</label>
                        <input id="signerName" type="text" wire:model="signerName" maxlength="120" autocomplete="name" class="{{ $inputClass }}" data-test="nome">
                    </div>
                    <div>
                        <label class="{{ $labelClass }}" for="signerDocument">CPF ou CNPJ{{ $refusing ? ' (opcional)' : '' }}</label>
                        <x-document-input id="signerDocument" model="signerDocument" />
                    </div>
                </div>

                @if ($refusing)
                    <div>
                        <label class="{{ $labelClass }}" for="reason">Por que não vai fazer? (ajuda a oficina)</label>
                        <textarea id="reason" wire:model="reason" rows="2" class="{{ $inputClass }}" data-test="motivo"></textarea>
                        @error('reason') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>
                    @error('signerName') <p class="rounded-lg bg-red-50 dark:bg-red-900/30 px-3 py-2 text-sm font-semibold text-red-700 dark:text-red-200" data-test="erro-resposta"><i class="fas fa-triangle-exclamation"></i> {{ $message }}</p> @enderror
                    <div class="flex flex-wrap justify-end gap-2">
                        <button type="button" wire:click="$set('refusing', false)" class="{{ $btnSecondary }}">Voltar</button>
                        <button type="button" wire:click="refuse" class="{{ $btnPrimary }} bg-red-600 hover:bg-red-700" data-test="confirmar-recusa">Confirmar: não vou fazer</button>
                    </div>
                @else
                    @if ($needsAuthorization)
                        <label class="flex items-center gap-3 min-h-11 rounded-lg bg-amber-50 dark:bg-amber-900/30 px-3 text-sm">
                            <input type="checkbox" wire:model="nonOriginal" class="size-5 rounded border-gray-300 text-brand-600" data-test="autoriza">
                            Autorizo a peça não original (paralela ou usada) indicada acima.
                        </label>
                    @endif
                    @if ($hasParts)
                        <fieldset class="rounded-lg border border-gray-200 dark:border-gray-700 p-3 text-sm space-y-1" data-test="pecas-trocadas">
                            <legend class="px-1 font-semibold">Quer ficar com as peças que forem trocadas?</legend>
                            <label class="flex items-center gap-3 min-h-11"><input type="radio" wire:model="replacedParts" value="sim" class="size-5 border-gray-300 text-brand-600" data-test="pecas-sim"> Sim, quero levar as peças velhas</label>
                            <label class="flex items-center gap-3 min-h-11"><input type="radio" wire:model="replacedParts" value="nao" class="size-5 border-gray-300 text-brand-600" data-test="pecas-nao"> Não, a oficina pode descartar</label>
                        </fieldset>
                    @endif
                    <label class="flex items-start gap-3 min-h-11 text-sm font-semibold">
                        <input type="checkbox" wire:model="agreed" class="mt-0.5 size-5 rounded border-gray-300 text-brand-600" data-test="li-e-aprovo">
                        Li e aprovo {{ $addendum ? 'este adendo' : 'este orçamento' }}, com todos os itens acima e nas condições informadas.
                    </label>
                    <div x-data="signaturePad" class="space-y-3" wire:ignore.self
                        x-on:resize.window.debounce.300ms="if (! dirty) init()">
                        <div>
                            <p class="{{ $labelClass }}">Sua assinatura</p>
                            <div class="relative rounded-lg bg-white border-2 border-dashed border-gray-300 overflow-hidden" wire:ignore>
                                <canvas x-ref="canvas" class="w-full block" style="height: 180px; touch-action: none;" data-test="assinatura"
                                    x-on:pointerdown.prevent="start($event)" x-on:pointermove.prevent="move($event)"
                                    x-on:pointerup.prevent="end()" x-on:pointerleave="end()" x-on:pointercancel="end()"></canvas>
                                <span x-show="! dirty" class="absolute inset-x-0 bottom-3 text-center text-xs text-gray-400 pointer-events-none">Assine aqui com o dedo</span>
                            </div>
                            <button type="button" x-on:click="clear()" class="mt-1 min-h-11 text-sm text-brand-600"><i class="fas fa-eraser"></i> Limpar e assinar de novo</button>
                        </div>
                        @if ($geoText !== '')
                            <p class="text-xs text-gray-500 whitespace-pre-line" data-test="aviso-localizacao">{{ $geoText }}{{ $geoRequired ? '' : "\nSe você não permitir, a aprovação vale do mesmo jeito." }}</p>
                        @endif
                        <p class="text-xs text-gray-500">Ficam registrados o seu nome, o documento, a assinatura, a hora e o aparelho. Para fazer só uma parte, fale com a oficina.</p>
                        <p x-show="warn" x-cloak x-text="warn" class="text-sm text-red-600"></p>
                        @error('signerName') <p class="rounded-lg bg-red-50 dark:bg-red-900/30 px-3 py-2 text-sm font-semibold text-red-700 dark:text-red-200" x-show="! warn" data-test="erro-resposta"><i class="fas fa-triangle-exclamation"></i> {{ $message }}</p> @enderror
                        <div class="flex flex-wrap justify-end gap-2" x-data="{ sending: false }">
                            <button type="button" wire:click="$set('refusing', true)" class="{{ $btnSecondary }}" data-test="recusar">Não vou fazer</button>
                            <button type="button" class="{{ $btnPrimary }}" data-test="aprovar" :disabled="sending"
                                x-on:click="
                                    warn = '';
                                    if (! dirty) { warn = 'Assine no quadro antes de aprovar.'; return }
                                    sending = true;
                                    locate().then((geo) => $wire.approve(dataUrl(), geo)).finally(() => sending = false)
                                ">
                                <i class="fas fa-signature"></i> <span x-text="sending ? 'Enviando…' : 'Aprovar e assinar {{ Money::brl((int) $s['total']) }}'">Aprovar e assinar {{ Money::brl((int) $s['total']) }}</span>
                            </button>
                        </div>
                    </div>
                @endif
            </div>
        @endif

        @if ($talk)
            <a href="{{ $talk }}" target="_blank" rel="noopener" class="{{ $btnSecondary }} w-full" data-test="falar-oficina"><i class="fab fa-whatsapp"></i> Falar com a oficina</a>
        @endif

        <p class="text-center text-xs text-gray-500">SHA-256 do orçamento: {{ substr($budget->snapshot_sha256, 0, 16) }}…</p>
    </div>
</div>
