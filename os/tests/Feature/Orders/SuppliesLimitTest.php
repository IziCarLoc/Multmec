<?php

namespace Tests\Feature\Orders;

use App\Enums\PartOrigin;
use App\Enums\Stage;
use App\Models\OrderItem;
use App\Models\ServiceOrder;
use App\Models\SupplyItem;
use App\Models\User;
use App\Services\Budgets\Budgets;
use App\Services\Delivery\Delivery;
use App\Services\Delivery\Uncharged;
use App\Services\Execution\FinalCheck;
use App\Services\Execution\WorkLog;
use App\Services\Items\OrderItems;
use App\Services\Items\Supplies;
use App\Services\Orders\StageGate;
use App\Services\Orders\StageMachine;
use App\Support\Settings;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/** Limite pré-aprovado de insumos (A3) e a pergunta obrigatória da conferência (A4). */
class SuppliesLimitTest extends TestCase
{
    use BuildsOrders;
    use RefreshDatabase;

    private User $giovana;

    private User $robson;

    private User $joao;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->giovana = User::factory()->atendimento()->create(['short_name' => 'Giovana']);
        $this->robson = User::factory()->mecanico()->create(['short_name' => 'Robson']);
        $this->joao = User::factory()->mecanico()->create(['short_name' => 'João']);
    }

    private function machine(): StageMachine
    {
        return app(StageMachine::class);
    }

    private function supplies(): Supplies
    {
        return app(Supplies::class);
    }

    private function labels(array $missing): array
    {
        return array_column($missing, 'label');
    }

    private function oil(): SupplyItem
    {
        return SupplyItem::query()->firstOrCreate(['description' => 'Óleo de teste 5W30'], ['unit' => 'L', 'price_cents' => 4500, 'cost_cents' => 3000]);
    }

    /** OS em execução, aprovada pelo fluxo de verdade, com o limite de insumos dado (nulo = padrão de Ajustes). */
    private function inExecution(?int $limitCents): ServiceOrder
    {
        $order = $this->order(Stage::AguardandoCotacao, ['diagnosis' => 'Pastilhas no fim', 'expected_date' => now()->addDay()->toDateString(), 'payment_terms' => 'Pix', 'supplies_limit_cents' => $limitCents]);
        $this->item($order, OrderItem::KIND_PART, ['description' => 'Jogo de pastilhas', 'origin' => PartOrigin::Estoque, 'needs_quote' => false, 'requires_photos' => false, 'price_cents' => 20000]);
        $this->item($order, OrderItem::KIND_SERVICE, ['description' => 'Troca das pastilhas', 'price_cents' => 15000]);
        $this->machine()->move($order, Stage::AguardandoCotacao, Stage::AguardandoAprovacao, $this->giovana);
        $budget = $order->budgets()->firstOrFail();
        app(Budgets::class)->approve($budget, ['method' => 'presencial', 'items' => $budget->items->pluck('id')->all(), 'signer_name' => 'Cliente de Teste', 'signer_document' => '52998224725'], $this->giovana);
        $order = $order->fresh();
        $this->machine()->move($order, $order->stage, Stage::EmExecucao, $this->robson);

        return $order->fresh();
    }

    private function inConference(?int $limitCents = null): ServiceOrder
    {
        $order = $this->inExecution($limitCents);
        app(WorkLog::class)->pause($order, $this->robson);

        return $this->machine()->move($order->fresh(), Stage::EmExecucao, Stage::EmConferencia, $this->robson)->fresh();
    }

    public function test_orcamento_leva_o_limite_e_o_resumo_avisa_o_cliente(): void
    {
        $order = $this->inExecution(10000);
        $budget = $order->budgets()->firstOrFail();

        $this->assertSame(10000, $budget->snapshot['miudos']['limite']);
        $this->assertStringContainsString('R$ 100,00', app(Budgets::class)->summary($budget));
        $this->assertSame(10000, $this->supplies()->limit($order));
    }

    public function test_sem_limite_o_orcamento_so_avisa_a_faixa_e_sem_nada_nao_escreve_nada(): void
    {
        Settings::set('supplies.limit_cents', null);
        $order = $this->order(Stage::AguardandoCotacao);
        $this->assertNull(Budgets::suppliesTerms($order));

        Settings::set('supplies.notice_min_cents', 2000);
        Settings::set('supplies.notice_max_cents', 8000);
        $text = Budgets::suppliesText(Budgets::suppliesTerms($order));

        $this->assertStringContainsString('R$ 20,00', $text);
        $this->assertStringContainsString('R$ 80,00', $text);

        Settings::set('supplies.limit_cents', 5000);
        $this->assertSame(5000, Budgets::suppliesTerms($order)['limite']);
        $this->assertSame(['limite' => null, 'aviso_de' => 2000, 'aviso_ate' => 8000], Budgets::suppliesTerms($order->fill(['supplies_limit_cents' => 0])));
    }

    public function test_miudo_dentro_do_limite_nao_pede_adendo_e_e_cobrado(): void
    {
        $order = $this->inExecution(10000);
        $before = app(Delivery::class)->amounts($order)['parts'];

        $item = $this->supplies()->use($order, $this->oil(), 2, $this->robson);

        $this->assertTrue($item->within_supplies_limit);
        $this->assertSame(OrderItem::APPROVED, $item->approval);
        $this->assertNull($item->budget_id);
        $this->assertSame([], $this->labels(app(Budgets::class)->draftItems($order)->all()));
        $this->assertNotContains('Item novo sem adendo enviado: Óleo de teste 5W30', $this->labels(app(StageGate::class)->missing($order->fresh(), Stage::EmConferencia)));
        $this->assertSame($before + 9000, app(Delivery::class)->amounts($order->fresh())['parts']);
        $this->assertSame(9000, $this->supplies()->used($order));
    }

    public function test_miudo_acima_do_limite_pede_adendo(): void
    {
        $order = $this->inExecution(10000);
        $this->supplies()->use($order, $this->oil(), 2, $this->robson);

        $over = $this->supplies()->use($order, $this->oil(), 1, $this->robson);

        $this->assertFalse($over->within_supplies_limit);
        $this->assertNull($over->approval);
        $this->assertContains('Item novo sem adendo enviado: Óleo de teste 5W30', $this->labels(app(StageGate::class)->missing($order->fresh(), Stage::EmConferencia)));
        $this->assertSame(9000, $this->supplies()->used($order));
    }

    public function test_insumo_sem_preco_nao_trava_concluir_o_servico_e_fica_para_a_entrega(): void
    {
        $order = $this->inExecution(10000);
        $this->supplies()->use($order, SupplyItem::create(['description' => 'Abraçadeira sem preço']), 2, $this->robson);

        $labels = $this->labels(app(StageGate::class)->missing($order->fresh(), Stage::EmConferencia));

        $this->assertNotContains('Item novo sem adendo enviado: Abraçadeira sem preço', $labels);
        $this->assertNotEmpty(app(Uncharged::class)->lines($order->fresh()));
    }

    public function test_sem_limite_todo_miudo_pede_adendo(): void
    {
        Settings::set('supplies.limit_cents', null);
        $order = $this->inExecution(null);

        $item = $this->supplies()->use($order, $this->oil(), 1, $this->robson);

        $this->assertFalse($item->within_supplies_limit);
        $this->assertContains('Item novo sem adendo enviado: Óleo de teste 5W30', $this->labels(app(StageGate::class)->missing($order->fresh(), Stage::EmConferencia)));
    }

    public function test_tirar_um_miudo_libera_o_limite_para_o_proximo_e_precificar_entra_na_conta(): void
    {
        $order = $this->inExecution(10000);
        $first = $this->supplies()->use($order, $this->oil(), 2, $this->robson);
        $second = $this->supplies()->use($order, $this->oil(), 1, $this->robson);
        $off = $this->supplies()->offList($order, 'Conector de teste', 1, $this->robson);

        $this->supplies()->remove($first, $this->robson);
        $this->assertTrue($second->fresh()->within_supplies_limit);
        $this->assertFalse($off->fresh()->within_supplies_limit);

        app(OrderItems::class)->update($off->fresh(), ['price_cents' => 1000], $this->giovana);
        $this->assertTrue($off->fresh()->within_supplies_limit);

        app(OrderItems::class)->update($off->fresh(), ['price_cents' => 9000], $this->giovana);
        $this->assertFalse($off->fresh()->within_supplies_limit);
        $this->assertNull($off->fresh()->approval);
    }

    public function test_os_nao_fica_pronta_sem_a_resposta_de_usou_algo_alem(): void
    {
        $order = $this->inConference();
        $question = 'Responder: usou algo além do que está na OS?';

        $this->assertContains($question, $this->labels(app(StageGate::class)->missing($order, Stage::ProntaRetirada, $this->joao)));

        try {
            $this->machine()->move($order, Stage::EmConferencia, Stage::ProntaRetirada, $this->joao);
            $this->fail('Sem a resposta, a OS não pode ficar pronta.');
        } catch (DomainException) {
            $this->assertSame(Stage::EmConferencia, $order->fresh()->stage);
        }

        app(FinalCheck::class)->answerSupplies($order, false, $this->joao);
        $order = $order->fresh();

        $this->assertSame(['nao', $this->joao->id], [$order->supplies_answer, $order->supplies_answered_by]);
        $this->assertNotNull($order->supplies_answered_at);
        $this->assertNotContains($question, $this->labels(app(StageGate::class)->missing($order, Stage::ProntaRetirada, $this->joao)));
    }

    public function test_corrigir_apaga_a_resposta_e_a_pergunta_volta_na_rodada_nova(): void
    {
        $order = $this->inConference();
        app(FinalCheck::class)->answerSupplies($order, false, $this->joao);

        $order = $this->machine()->move($order->fresh(), Stage::EmConferencia, Stage::EmExecucao, $this->joao, 'Faltou apertar a roda');
        $order = $this->machine()->move($order->fresh(), Stage::EmExecucao, Stage::EmConferencia, $this->robson)->fresh();

        $this->assertNull($order->supplies_answer);
    }

    public function test_na_conferencia_sim_lanca_miudo_e_o_que_passa_do_limite_trava_a_liberacao(): void
    {
        $order = $this->inConference(5000);
        app(FinalCheck::class)->answerSupplies($order, true, $this->joao);

        $inside = $this->supplies()->use($order->fresh(), $this->oil(), 1, $this->joao);
        $this->assertTrue($inside->within_supplies_limit);
        $this->assertEmpty(array_filter($this->labels(app(FinalCheck::class)->missing($order->fresh(), $this->joao)), fn ($label) => str_starts_with($label, 'Item sem aceite')));

        $this->supplies()->use($order->fresh(), $this->oil(), 1, $this->joao);
        $this->assertNotEmpty(array_filter($this->labels(app(FinalCheck::class)->missing($order->fresh(), $this->joao)), fn ($label) => str_starts_with($label, 'Item sem aceite do cliente: Óleo de teste 5W30')));
    }

    public function test_tela_da_conferencia_pergunta_e_sim_abre_a_lista(): void
    {
        $order = $this->inConference();
        $this->oil();

        Livewire::actingAs($this->joao)->test('pages::auth.orders.final-check', ['order' => $order])
            ->assertSee('Usou algo além do que está na OS?')
            ->assertSee('Sem esta resposta a OS não fica pronta.')
            ->call('answerSupplies', true)
            ->assertHasNoErrors()
            ->assertSee('Usei mais alguma coisa')
            ->assertSee('Óleo de teste 5W30')
            ->assertDontSee('45,00');

        $this->assertSame('sim', $order->fresh()->supplies_answer);
    }

    public function test_quem_executou_nao_responde_a_pergunta(): void
    {
        $order = $this->inConference();

        $this->expectException(DomainException::class);
        app(FinalCheck::class)->answerSupplies($order, false, $this->giovana);
    }
}
