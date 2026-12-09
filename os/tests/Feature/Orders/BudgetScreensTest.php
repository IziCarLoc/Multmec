<?php

namespace Tests\Feature\Orders;

use App\Enums\MediaKind;
use App\Enums\Stage;
use App\Models\Budget;
use App\Models\Consent;
use App\Models\OrderItem;
use App\Models\ServiceOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Budgets\BudgetMedia;
use App\Services\Budgets\Budgets;
use App\Services\Media\MediaStore;
use App\Services\Orders\StageMachine;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

class BudgetScreensTest extends TestCase
{
    use BuildsOrders;
    use RefreshDatabase;

    private const CPF = '52998224725';

    /** OS em orçamento: peça do estoque (sem cotar) e serviço, ainda sem preço nem condições. */
    private function quotingOrder(): ServiceOrder
    {
        $order = $this->order(Stage::AguardandoCotacao, ['diagnosis' => 'Pastilhas no fim']);
        $this->item($order, OrderItem::KIND_PART, ['description' => 'Jogo de pastilhas', 'origin' => 'estoque', 'needs_quote' => false, 'cost_cents' => 9000]);
        $this->item($order, OrderItem::KIND_SERVICE, ['description' => 'Troca das pastilhas']);

        return $order;
    }

    private function sentBudget(ServiceOrder $order, User $by): Budget
    {
        OrderItem::query()->where('service_order_id', $order->id)->update(['price_cents' => 15000]);
        $order->update(['expected_date' => now()->addDay()->toDateString(), 'payment_terms' => 'Pix na retirada']);
        app(StageMachine::class)->move($order, Stage::AguardandoCotacao, Stage::AguardandoAprovacao, $by);

        return $order->budgets()->firstOrFail();
    }

    public function test_orcamento_e_so_do_atendimento_e_a_margem_so_do_gestor(): void
    {
        $order = $this->quotingOrder();
        OrderItem::query()->where('service_order_id', $order->id)->update(['price_cents' => 15000]);

        $this->actingAs(User::factory()->mecanico()->create());
        Livewire::test('pages::auth.orders.show', ['order' => $order])->assertDontSee('data-test="aba-orcamento"', false);
        Livewire::test('pages::auth.orders.budget', ['order' => $order])->assertForbidden();

        $this->actingAs(User::factory()->atendimento()->create());
        Livewire::test('pages::auth.orders.budget', ['order' => $order])->assertSee('Montar o orçamento')->assertDontSee('margem');

        $this->actingAs(User::factory()->gestor()->create());
        Livewire::test('pages::auth.orders.budget', ['order' => $order])->assertSee('margem 40%');
    }

    public function test_pdf_enviado_nao_e_trocado_pelo_navegador(): void
    {
        $order = $this->quotingOrder();
        $this->actingAs(User::factory()->atendimento()->create());

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test('pages::auth.orders.budget', ['order' => $order])->set('preparedPath', $order->storageDir().'/qualquer.pdf');
    }

    public function test_montar_o_orcamento_pela_tela(): void
    {
        $order = $this->quotingOrder();
        [$part, $service] = $order->items()->get()->all();
        $this->actingAs($giovana = User::factory()->atendimento()->create());

        $page = Livewire::test('pages::auth.orders.budget', ['order' => $order])
            ->assertSee('Falta para enviar')
            ->set("prices.{$part->id}", '1.234,56')
            ->set("prices.{$service->id}", '200')
            ->assertSee('R$ 1.434,56')
            ->set('expectedDate', now()->addDays(2)->toDateString())
            ->set('paymentTerms', 'Pix na retirada')
            ->call('saveConditions')
            ->assertDispatched('toast', type: 'success')
            ->assertSee('Pronto. Use');

        $this->assertSame([123456, 20000], [$part->fresh()->price_cents, $service->fresh()->price_cents]);
        $this->assertSame('Pix na retirada', $order->fresh()->payment_terms);

        // Enviar pelo Próximo passo congela; a aba passa a mostrar o orçamento enviado.
        Livewire::test('pages::auth.orders.show', ['order' => $order])->call('advance', 'aguardando_aprovacao')->assertSet('loadedStage', 'aguardando_aprovacao');
        Livewire::test('pages::auth.orders.budget', ['order' => $order->fresh()])
            ->assertSee('Pronto para enviar')
            ->assertSee('Registrar aceite')
            ->assertDontSee('Montar o orçamento');
        $page->assertOk();
    }

    public function test_registrar_aceite_pelo_proximo_passo(): void
    {
        $order = $this->quotingOrder();
        $this->actingAs($giovana = User::factory()->atendimento()->create());
        $budget = $this->sentBudget($order, $giovana);

        Livewire::test('pages::auth.orders.show', ['order' => $order->fresh()])
            ->assertSet('tab', 'orcamento')
            ->call('advance', 'aprovada')
            ->assertSet('decisionToOpen', 'aceite')
            ->assertDispatched('open-decision', kind: 'aceite');

        Livewire::test('pages::auth.orders.budget', ['order' => $order->fresh(), 'open' => 'aceite'])
            ->assertSet('deciding', 'aceite')
            ->assertSet('method', 'mensagem')
            ->set('signerDocument', self::CPF)
            ->set('messageText', 'Pode fazer')
            ->call('saveDecision', null)
            ->assertDispatched('toast', type: 'success')
            ->assertSet('deciding', null)
            ->assertSee('Aprovado');

        $this->assertSame(Stage::Aprovada, $order->fresh()->stage);
        $this->assertSame(Budget::STATUS_APPROVED, $budget->fresh()->status);
    }

    public function test_recusa_pela_tela_pede_o_motivo(): void
    {
        $order = $this->quotingOrder();
        $this->actingAs($giovana = User::factory()->atendimento()->create());
        $this->sentBudget($order, $giovana);

        Livewire::test('pages::auth.orders.budget', ['order' => $order->fresh()])
            ->call('openDecision', 'recusa')
            ->set('method', 'presencial')
            ->call('saveDecision', null)
            ->assertDispatched('toast', type: 'error')
            ->set('reason', 'Vai fazer em outra oficina')
            ->set('diagnosisFee', '80,00')
            ->call('saveDecision', null)
            ->assertDispatched('toast', type: 'success');

        $this->assertSame(Stage::Recusada, $order->fresh()->stage);
        $this->assertSame(8000, $order->budgets()->first()->diagnosis_fee_cents);
    }

    public function test_cliente_responde_pelo_link_sem_login(): void
    {
        $order = $this->quotingOrder();
        $giovana = User::factory()->atendimento()->create();
        $budget = $this->sentBudget($order, $giovana);
        $link = app(Budgets::class)->createLink($budget, $giovana);

        // Abrir (ou a prévia do WhatsApp) não muda nada.
        $this->get('/orcamento/'.$link->token)->assertOk()->assertSee('Jogo de pastilhas')->assertSee('R$ 300,00');
        $this->assertSame(Budget::STATUS_SENT, $budget->fresh()->status);
        $this->get('/orcamento/'.str_repeat('a', 43))->assertNotFound();

        [$part, $service] = $budget->items->all();

        // Sem caixas de marcar: o cliente aprova tudo ou recusa. Antes, responde sobre as peças trocadas.
        Livewire::test('pages::public.budget', ['token' => $link->token])
            ->assertDontSee('type="checkbox" wire:model.live="approvedItems"', false)
            ->assertSee('Necessário')
            ->assertSee('Falar com a oficina')
            ->set('signerName', 'Cliente de Teste')
            ->set('signerDocument', self::CPF)
            ->call('approve', $this->inkSignature())
            ->assertHasErrors('signerName')
            ->set('agreed', true)
            ->call('approve', $this->inkSignature())
            ->assertHasErrors('signerName')
            ->set('replacedParts', 'sim')
            ->call('approve')
            ->assertHasErrors('signerName')
            ->call('approve', $this->inkSignature(), ['status' => 'nao_autorizada'])
            ->assertSet('answered', 'aprovado')
            ->assertSee('Orçamento aprovado')
            ->assertSee('Baixar o orçamento assinado');

        $this->assertSame(Stage::Aprovada, $order->fresh()->stage);
        $this->assertSame([OrderItem::APPROVED, OrderItem::APPROVED], [$part->fresh()->approval, $service->fresh()->approval]);
        $this->assertTrue($budget->fresh()->replaced_parts_wanted);

        // Usado: a página só mostra a resposta.
        $this->get('/orcamento/'.$link->token)->assertOk()->assertSee('Orçamento aprovado')->assertDontSee('data-test="aprovar"', false);
    }

    public function test_tela_mostra_a_situacao_do_link_e_cancela(): void
    {
        $order = $this->quotingOrder();
        $giovana = User::factory()->atendimento()->create();
        $budget = $this->sentBudget($order, $giovana);
        $link = app(Budgets::class)->createLink($budget, $giovana);

        $this->get('/orcamento/'.$link->token)->assertOk();
        $this->assertSame(1, $link->visits()->count());

        Livewire::actingAs($giovana)->test('pages::auth.orders.budget', ['order' => $order->fresh()])
            ->assertSee('Visualizado em')
            ->assertSee('Cancelar link')
            ->call('revokeLink')
            ->assertSee('Link cancelado em')
            ->assertDontSee('data-test="cancelar-link"', false);

        $this->get('/orcamento/'.$link->token)->assertOk()->assertDontSee('data-test="aprovar"', false);
    }

    public function test_respostas_pelo_link_tem_limite_de_tentativas(): void
    {
        $order = $this->quotingOrder();
        $giovana = User::factory()->atendimento()->create();
        $link = app(Budgets::class)->createLink($this->sentBudget($order, $giovana), $giovana);
        $screen = Livewire::test('pages::public.budget', ['token' => $link->token]);

        foreach (range(1, 10) as $try) {
            $screen->call('approve');
        }

        $screen->set('signerName', 'Cliente de Teste')->set('signerDocument', self::CPF)->set('replacedParts', 'nao')->set('agreed', true)->call('approve', $this->inkSignature())->assertHasErrors('signerName');
        $this->assertSame(Budget::STATUS_SENT, $link->budget->fresh()->status);
    }

    public function test_link_mostra_so_as_midias_escolhidas_e_nunca_custo_fornecedor_ou_outra_os(): void
    {
        Storage::fake('local');
        $order = $this->quotingOrder();
        $giovana = User::factory()->atendimento()->create();
        $robson = User::factory()->mecanico()->create();
        $supplier = Supplier::query()->create(['name' => 'Fornecedor Secreto Ltda', 'kind' => 'pecas']);
        $order->items()->where('kind', OrderItem::KIND_PART)->update(['supplier_id' => $supplier->id]);
        $store = app(MediaStore::class);
        $photo = fn () => [$file = UploadedFile::fake()->image('defeito.jpg', 800, 600), hash_file('sha256', $file->getRealPath())];

        [$file, $hash] = $photo();
        $shown = $store->storePhoto($order, MediaKind::Diagnostico, $file, $hash, null, $robson);
        [$file, $hash] = $photo();
        $hidden = $store->storePhoto($order, MediaKind::Diagnostico, $file, $hash, null, $robson);
        [$file, $hash] = $photo();
        $entry = $store->storePhoto($order, MediaKind::Entrada, $file, $hash, null, $robson, ['position' => 'frente']);
        $other = $this->order(Stage::EmDiagnostico);
        [$file, $hash] = $photo();
        $foreign = $store->storePhoto($other, MediaKind::Diagnostico, $file, $hash, null, $robson);

        $media = app(BudgetMedia::class);
        $part = $order->items()->where('kind', OrderItem::KIND_PART)->firstOrFail();
        $media->linkItem($shown, $part->id, $giovana);
        $media->setVisible($hidden, false, $giovana);

        $budget = $this->sentBudget($order, $giovana);
        $link = app(Budgets::class)->createLink($budget, $giovana);
        $url = fn ($m, $variant = 'foto') => '/orcamento/'.$link->token.'/midia/'.$m->id.'/'.$variant;

        $this->assertSame([$shown->id], array_column($budget->snapshot['midias'], 'id'));
        $this->get('/orcamento/'.$link->token)->assertOk()
            ->assertSee('O que encontramos')
            ->assertSee($url($shown, 'mini'), false)
            ->assertDontSee($url($hidden, 'mini'), false)
            ->assertDontSee('Fornecedor Secreto')
            ->assertDontSee('90,00');

        $this->get($url($shown))->assertOk();
        $this->get($url($shown, 'mini'))->assertOk();
        $this->get($url($shown, 'original'))->assertNotFound();
        $this->get($url($hidden))->assertNotFound();
        $this->get($url($entry))->assertNotFound();
        $this->get($url($foreign))->assertNotFound();
        $this->get('/orcamento/'.str_repeat('a', 43).'/midia/'.$shown->id.'/foto')->assertNotFound();

        app(Budgets::class)->revokeLink($link, $giovana);
        $this->get($url($shown))->assertNotFound();
    }

    public function test_atendimento_escolhe_as_midias_do_link_na_montagem(): void
    {
        Storage::fake('local');
        $order = $this->quotingOrder();
        OrderItem::query()->where('service_order_id', $order->id)->update(['price_cents' => 15000]);
        $giovana = User::factory()->atendimento()->create();
        $file = UploadedFile::fake()->image('defeito.jpg', 800, 600);
        $photo = app(MediaStore::class)->storePhoto($order, MediaKind::Diagnostico, $file, hash_file('sha256', $file->getRealPath()), null, User::factory()->mecanico()->create());

        $this->assertTrue($photo->fresh()->show_to_customer);

        Livewire::actingAs($giovana)->test('pages::auth.orders.budget', ['order' => $order])
            ->assertSee('O que o cliente vê no link')
            ->call('toggleCustomerMedia', $photo->id)
            ->assertSee('Não mostrar');

        $this->assertFalse($photo->fresh()->show_to_customer);
    }

    public function test_pdf_do_orcamento_so_para_quem_ve_preco(): void
    {
        $order = $this->quotingOrder();
        $giovana = User::factory()->atendimento()->create();
        $budget = $this->sentBudget($order, $giovana);

        $this->actingAs($giovana)->get(route('orders.budget.pdf', ['order' => $order, 'budget' => $budget]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($giovana)->get(route('orders.budget.preview', $order))->assertOk();
        $this->actingAs(User::factory()->mecanico()->create())->get(route('orders.budget.pdf', ['order' => $order, 'budget' => $budget]))->assertForbidden();
    }

    public function test_mecanico_ve_a_aprovacao_sem_preco(): void
    {
        $order = $this->quotingOrder();
        $giovana = User::factory()->atendimento()->create();
        $budget = $this->sentBudget($order, $giovana);
        app(Budgets::class)->approve($budget, ['method' => 'presencial', 'items' => [$budget->items->first()->id], 'signer_name' => 'Cliente de Teste', 'signer_document' => self::CPF], $giovana);

        $this->actingAs(User::factory()->mecanico()->create());
        Livewire::test('pages::auth.orders.items', ['order' => $order->fresh()])
            ->assertSee('Aprovado')
            ->assertSee('Recusado pelo cliente')
            ->assertDontSee('R$');
    }

    public function test_aceite_pelo_link_grava_assinatura_localizacao_telefone_e_pdf_assinado_com_trilha(): void
    {
        Storage::fake('local');
        $order = $this->quotingOrder();
        $giovana = User::factory()->atendimento()->create();
        $budget = $this->sentBudget($order, $giovana);
        $link = app(Budgets::class)->createLink($budget, $giovana);
        $this->get('/orcamento/'.$link->token)->assertOk();

        // Antes da resposta não existe PDF assinado.
        $this->get('/orcamento/'.$link->token.'/assinado.pdf')->assertNotFound();

        Livewire::test('pages::public.budget', ['token' => $link->token])
            ->set('signerName', 'Cliente de Teste')->set('signerDocument', self::CPF)->set('replacedParts', 'nao')->set('agreed', true)
            ->call('approve', $this->inkSignature(), ['status' => 'obtida', 'lat' => -29.6842, 'lng' => -53.8069, 'accuracy' => 24.6])
            ->assertSet('answered', 'aprovado');

        $budget->refresh();
        $consent = $budget->consent;
        $this->assertSame(Consent::METHOD_LINK, $consent->method);
        $this->assertSame([Consent::GEO_OBTAINED, -29.6842, -53.8069, 25], [$consent->geo_status, $consent->geo_lat, $consent->geo_lng, $consent->geo_accuracy_m]);
        $this->assertSame($link->fresh()->sent_to_phone, $consent->signer_phone);
        $this->assertNotNull($consent->signature_sha256);
        Storage::disk('local')->assertExists($consent->signature_path);
        $this->assertSame($budget->snapshot_sha256, $consent->snapshot['orcamento_sha256']);

        // O PDF assinado sai pelo mesmo link, fica guardado e não muda mais.
        $first = $this->get('/orcamento/'.$link->token.'/assinado.pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $budget->refresh();
        $this->assertSame(hash('sha256', $first), $budget->signed_pdf_sha256);
        Storage::disk('local')->assertExists($budget->signed_pdf_path);
        $this->assertSame($first, $this->get('/orcamento/'.$link->token.'/assinado.pdf')->getContent());

        // Outro token não baixa nada; o atendimento vê a localização e baixa o mesmo arquivo.
        $this->get('/orcamento/'.str_repeat('b', 43).'/assinado.pdf')->assertNotFound();
        Livewire::actingAs($giovana)->test('pages::auth.orders.budget', ['order' => $order->fresh()])->assertSee('Localização')->assertSee('PDF assinado');
        $this->assertSame($first, $this->actingAs($giovana)->get(route('orders.budget.pdf', [$order, $budget]).'?assinado=1')->getContent());
    }

    public function test_cliente_assina_com_a_localizacao_negada_e_so_trava_se_o_ajuste_exigir(): void
    {
        Storage::fake('local');
        $giovana = User::factory()->atendimento()->create();
        $data = ['signer_name' => 'Cliente de Teste', 'signer_document' => self::CPF, 'replaced_parts' => false, 'signature' => $this->inkSignature()];

        // Padrão: negar a localização não impede; fica gravado que não autorizou. Coordenada absurda não entra.
        $budget = $this->sentBudget($this->quotingOrder(), $giovana);
        $link = app(Budgets::class)->createLink($budget, $giovana);
        app(Budgets::class)->answerByLink($link, true, $data + ['geo' => ['status' => 'nao_autorizada', 'lat' => 1, 'lng' => 2]], '200.1.2.3', 'Android');
        $consent = $budget->fresh()->consent;
        $this->assertSame([Consent::GEO_DENIED, null, null], [$consent->geo_status, $consent->geo_lat, $consent->geo_lng]);

        $budget = $this->sentBudget($this->quotingOrder(), $giovana);
        $link = app(Budgets::class)->createLink($budget, $giovana);
        app(Budgets::class)->answerByLink($link, true, $data + ['geo' => ['status' => 'obtida', 'lat' => 500, 'lng' => 2]], '200.1.2.3', 'Android');
        $this->assertSame(Consent::GEO_UNAVAILABLE, $budget->fresh()->consent->geo_status);

        // Sem assinatura desenhada não aprova.
        $budget = $this->sentBudget($this->quotingOrder(), $giovana);
        $link = app(Budgets::class)->createLink($budget, $giovana);

        try {
            app(Budgets::class)->answerByLink($link, true, ['signature' => null] + $data, '200.1.2.3', 'Android');
            $this->fail('Sem assinatura não aprova.');
        } catch (\DomainException) {
            $this->assertSame(Budget::STATUS_SENT, $budget->fresh()->status);
        }

        // Ajuste ligado: sem localização não aprova pelo link; com ela, aprova. A recusa nunca pede.
        Settings::set('link_geo_required', true);

        try {
            app(Budgets::class)->answerByLink($link, true, $data + ['geo' => ['status' => 'nao_autorizada']], '200.1.2.3', 'Android');
            $this->fail('Com o ajuste ligado, a localização é exigida.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('localização', $e->getMessage());
        }

        app(Budgets::class)->answerByLink($link->fresh(), true, $data + ['geo' => ['status' => 'obtida', 'lat' => -29.7, 'lng' => -53.8, 'accuracy' => 10]], '200.1.2.3', 'Android');
        $this->assertSame(Budget::STATUS_APPROVED, $budget->fresh()->status);

        $budget = $this->sentBudget($this->quotingOrder(), $giovana);
        $link = app(Budgets::class)->createLink($budget, $giovana);
        app(Budgets::class)->answerByLink($link, false, ['reason' => 'ficou caro', 'signer_name' => 'Cliente de Teste'], '200.1.2.3', 'Android');
        $this->assertSame(Budget::STATUS_REFUSED, $budget->fresh()->status);
    }
}
