# Sistema de OS da Multmec Liberdade — convenções para o Claude

Pasta `os/` do repositório Multmec. O financeiro em Node (`app/`) foi substituído pelo Financeiro daqui e fica só como referência: não mexer nele.

## Banco de dados: produção é MySQL/MariaDB (Hostinger); testes são SQLite
- **Nome de índice, unique e foreign key: no máximo 64 caracteres** no MySQL. Índice ou unique composto sempre com nome curto explícito. `MigrationIdentifierLengthTest` trava.
- DDL do MySQL não volta atrás. Migration nova tem que poder rodar de novo (`Schema::hasTable`, `hasColumn`, `hasIndex`).
- Migration que já rodou em produção não muda: correção vira migration nova.
- O CI roda os testes também com MariaDB.

## Código
- Laravel 12 + Livewire 4 (componentes de arquivo único em `resources/views/pages/**`, rota `Route::livewire('/x', 'pages::pasta.nome')`), Alpine inline, Tailwind compilado, Font Awesome 6.0 por CDN.
- Nada de React, Vue, Inertia, API interna ou `fetch` nas telas: o estado é do Livewire. Envio de arquivo usa `$wire.upload(...)`.
- Campo que grava sozinho ao sair usa `wire:model.live.blur`: no Livewire 4 o `.blur` sem `.live` não envia nada ao servidor (`WireModelSyncTest` trava). Hook `updatedX($value, $key)` de array recebe às vezes a lista inteira (`$key` nulo).
- Diretiva Blade nunca colada em letra/número (`@endif @if`, não `@endif@if`). `BladeDirectiveSpacingTest` trava.
- Dinheiro sempre em centavos (inteiro). Datas só-data com o cast `App\Casts\DateOnly`. Hora que vale como prova é sempre a do servidor.
- Regra de negócio em `app/Services`. Erro para o operador é `DomainException` com mensagem em português.
  - Nas telas, a ação passa por `RunsDomainActions::attempt(fn () => …, 'campo')`; nada de `try/catch` solto.
- Perfis fixos (`App\Enums\Role`): gestor, atendimento, mecanico.
  - Gates `gestor`, `atendimento` e `oficina`; o gestor passa em todos.
  - "Responsável" é sempre um usuário escolhido da lista (`User::forPicker()`), nunca texto livre. Toda ação relevante grava o autor.
- Etapa da OS só muda por `App\Services\Orders\StageMachine` (`move`, `back`, `cancel`), passando a etapa que a tela mostrava; o "Falta para avançar" de cada etapa fica em `StageGate::missing()` e cada entrega acrescenta as regras dela ali (a tela e o servidor usam a mesma lista). Nunca `update(['stage' => …])`.
- Placa: `Vehicle::byPlate()` (antiga e Mercosul são o mesmo carro, `plate_key`); telefone/WhatsApp: `App\Support\Phone` (dígitos sem o 55; `whatsappLink()` monta o `wa.me`). Placa na tela: `<x-plate>`; etapa: `<x-stage-badge>`; cartão: `<x-order-card>`.
- Mecânico não vê preço, custo nem lucro em tela nenhuma; o atendimento não vê lucro nem margem.
- Ajustes: `App\Support\Settings::get()`, que lê o banco ou cai em `config/oficina.php`. Textos jurídicos são modelos `[REVISAR]`: nunca inventar linguagem jurídica, valor de torque ou prazo legal.
- Fotos:
  - O celular reduz a foto para 1.600 px e calcula o SHA-256 (`window.sha256File`).
  - O servidor confere o hash e recusa a foto se ele faltar ou não bater.
  - O servidor guarda o arquivo recebido intacto e uma cópia carimbada (`App\Services\Media\PhotoStamper`, desenho do v12).
  - Arquivos ficam no disco privado, servidos só por rota com login (`media.show`). Foto entra só por `App\Services\Media\MediaStore::storePhoto()`; na tela, `x-data="photoCapture"` + `take($event, 'slot')` chamam `savePhoto(slot, hash, horaDaFoto)` do componente. Foto refeita não se apaga (fica `replaced_at`).
  - Marcas de avaria ficam em `damages.marks` (x/y de 0 a 1); o PDF desenha numa cópia (`DamageMarks`).
- Vistoria de entrada (`App\Services\Inspections`): parte A em `EntryInspection`, parte B em `TechnicalChecklist`, envio/assinatura em `InspectionDelivery`. Só muda na etapa "Em vistoria"; se mudar depois de enviada/assinada, precisa enviar de novo (o resumo dos dados tem SHA-256, o do momento em que o PDF foi gerado). Caminho de PDF preparado na tela é `#[Locked]` (vistoria e orçamento).
- Peças e serviços da OS: `App\Services\Items\OrderItems` (o mecânico lança descrição, quantidade, horas e prioridade; origem, fornecedor/prestador e custo são do atendimento e o serviço recusa campo comercial vindo do mecânico). Item só muda no diagnóstico (e na cotação pelo atendimento); depois do orçamento, item novo é adendo.
- Miúdos: `App\Services\Items\Supplies` (catálogo `supply_items` em Ajustes > Miúdos, só o gestor; tela `pages::auth.orders.supplies`, usada na execução e na conferência). O mecânico escolhe da lista e informa a quantidade; **a lista dele nunca leva preço nem custo** (`picker()` devolve só id, descrição e unidade; o teste trava). Item fora da lista fica `needs_pricing` até o atendimento pôr o preço. O limite pré-aprovado é o que foi no orçamento aceito (`snapshot.miudos.limite`; padrão em Ajustes `supplies.*`, por OS em `service_orders.supplies_limit_cents`): `Supplies::rebalance()` marca quem cabe (`within_supplies_limit`, já aprovado, sem adendo) e o resto segue o adendo. Preço, limite e faixa do aviso nascem em branco: nunca inventar valor.
- Conferência: a pergunta "Usou algo além do que está na OS?" (`FinalCheck::answerSupplies`) é obrigatória para liberar e volta em branco a cada rodada.
- Cotação: `App\Services\Quotes\Quotations` (código COT-AAAA-NNNN, mensagem, `wa.me` por fornecedor, respostas, vencedor que preenche o item; a resposta do vencedor mudou, o item acompanha; item congelado no orçamento não muda). **A mensagem ao fornecedor nunca leva nome, CPF, telefone ou e-mail do cliente**: só o carro e as peças (o teste trava). Peça "do cliente" ou "do estoque" não vai para a cotação (`PartOrigin::skipsQuote()`).
- Orçamento: `App\Services\Budgets\Budgets`. "Enviar orçamento ao cliente" (StageMachine) congela uma cópia (`budgets.snapshot` + SHA-256) e trava os itens; PDF, resumo e link saem da cópia. Aceite (de todos ou de parte dos itens) e recusa só por `approve()`/`refuse()` (ou `answerByLink()`), que gravam o `Consent` e mudam a etapa. Carro da Izi: alçada (`izi_approval_limit_cents`; acima, só o gestor). Peça paralela/usada pede autorização. Depois do aceite, item novo vira adendo (`sendAddendum`). O gestor voltar a etapa cancela o orçamento e os links.
- Link do cliente (`/orcamento/{token}`, sem login): abrir não muda nada; só o botão grava, uma vez, dentro da validade (conta do primeiro envio). Cada abertura vira uma linha em `public_link_views` (hora do servidor, IP, aparelho); a situação para o atendimento sai de `PublicLink::status()`; cancelar é `Budgets::revokeLink()`; as respostas têm limite de tentativas por IP.
  - O cliente **não desmarca item**: aprova tudo ou recusa (aceite de parte dos itens é só pela oficina). Se o orçamento tem peça, ele responde se quer as peças trocadas (`budgets.replaced_parts_wanted`, também no `Consent`).
  - Fotos e vídeos do link: só mídia com `media.show_to_customer` (foto `MediaKind::Diagnostico` e vídeo nascem marcados; o atendimento tira ou põe na tela do orçamento, `Budgets\BudgetMedia`). A lista vai na cópia congelada (`snapshot.midias`) e a rota `budget.public.media` só serve o que está nela, na versão carimbada ou miniatura, nunca o original; link cancelado responde 404. "Falar com a oficina" usa o ajuste `workshop_whatsapp` (ou o telefone da unidade).
- Execução e conferência (`App\Services\Execution`): `WorkLog` (apontamento; com o ajuste `final_check_independent` ligado, quem apontou tempo na OS não confere, e desligado, que é o padrão atual, o próprio mecânico confere e o aceite grava `conferente_executou`; "Iniciar serviço" só abre apontamento de mecânico, o gestor que toca não vira executor), `Execution` (peça recebida/não usada, fotos da peça ligadas por `media.os_item_id`, torque digitado pela oficina, nunca pelo atendimento nem um padrão) e `FinalCheck` (modelos em `checklist_items` kind `conferencia`, rodada em `os_checklist_items.round`; CORRIGIR volta para a execução e abre rodada nova, em que fotos das rodas e test drive são refeitos (os anteriores ficam: fotos com `replaced_at`, test drive no AuditLog); a liberação grava um `Consent` de quem conferiu). Os efeitos de etapa (aguardando peças automático, apontamento ao iniciar, rodada nova, liberação) ficam em `StageMachine::executionEffects()`.
- Entrega: `App\Services\Delivery\Delivery` (fotos de saída, termo de retirada = `Consent` purpose `retirada`, nota e resumo fiscal). Na entrega nascem o "A receber" (`Finance\Receivables::create` com `service_order_id`) e os pagamentos de prestador (`Finance\ProviderPayments`); o custo do prestador entra no lucro por `Finance\Profit::providerCost()` (proporcional às parcelas). PDF completo: `Orders\OrderPdf`; Por mês: `Orders\MonthlyReport`.
- Vídeo entra só por `MediaStore::storeVideo()` (até 20 MB, hash conferido, guardado como chegou; a tela põe OS, placa e hora do servidor por cima).
- Financeiro (`App\Services\Finance`, telas em `pages/auth/finance`, rotas `/financeiro`): só gestor e atendimento (trait `FinanceAccess`).
  - **O atendimento nunca vê lucro nem margem** (Painel, formulário, lista, "Por mês"): a tela pergunta `canSeeProfit()` antes de calcular ou mostrar.
  - Lucro só em `Profit`: bruto = total − peças − frete − prestador (`providerCost()`, proporcional às parcelas); da peça = (total − mão de obra) − peças − frete. "Cliente trouxe a peça" zera as peças.
  - Parcela é uma linha própria (`Installments::split`, centavos exatos, o resto nas primeiras); editar uma nunca apaga nem recria as outras.
  - A situação do "A receber" sai dos pagamentos (`Receivables` refaz `paid_cents`/`received_on`); parcial vencido é vencido. Baixa como prejuízo (`Receivables::writeOff`) é uma transação só e o lançamento baixado nunca reabre.
  - Recebimento pela matriz não entra em saldo, lucro, "a receber" nem inadimplência (`Receivable::counted()`). Painel conta pago, recebido e prejuízo na data em que aconteceram (`FinanceSummary`); janelas de vencimento em `DueWindow`.
- Financeiro 2b (parte A):
  - Faturamento (Meta do mês, cascata, relatórios) só por `Finance\Revenue`: A receber `billed()` (sem matriz e sem "saldo anterior", `opening_balance`), na data `service_date` (ou o vencimento), parcelas da mesma OS = uma OS; custos pelo `Profit` (`providerCosts()` em lote).
  - Regras do dinheiro (meta, %, sábado, feriados, saldo do banco, trava do crédito) em `Finance\MoneyRules` (Ajustes `finance.*`). Em branco = "preencher": nunca supor imposto, meta ou percentual. Dias úteis: `App\Support\BusinessDays` (nacionais fixos + Páscoa marcada + extras).
  - Crédito a prazo: `Finance\Credit`. A prazo = parcelado ou vencendo depois de hoje e não pago na hora. `Receivables::create/update` e `Delivery::deliver` chamam `Credit::authorize`: travado, sem limite ou acima do limite só com `credit_release` (motivo, só o gestor) ou a liberação com data do cliente, e vai para o AuditLog. Tipo/prazo/limite e saldo anterior só o gestor. Importação histórica cria o `Receivable` direto (fora da trava).
  - Contas fixas: `Finance\RecurringBills` (par modelo + mês único, `generated_through`: conta excluída não volta; agendador diário). A categoria da conta (`ExpenseCategory`) é o que a cascata soma; conta sem categoria é boleto de peça.
- Importação da planilha CONTROLE SERVIÇOS: `App\Services\Import\SpreadsheetImport` (regras do `importar.js`; `legacy_id` "planilha:…"; pagamento com `legacy_id` "planilha:…" é quitação histórica e não entra no caixa).
- Blade: `@php(...)` de uma linha antes de um bloco `@php … @endphp` engole o trecho entre eles (o Blade casa até o próximo `@endphp`); na dúvida, use o bloco.
- Conferência de compras (`App\Services\Purchases`, telas em `pages/auth/finance/purchases`, rotas `/financeiro/compras`): leitura pura (boleto, texto do boleto, chave e XML da NF-e, DANFE, DDA) em `App\Support\Purchases`, com os vetores de teste do Node.
  - Boleto de fornecedor é `BankSlip` e a conta do A pagar dele é `payable_id` (`BankSlips` cria ou adota a conta do mesmo fornecedor, valor e vencimento). A trava fica em `PaymentLock`, chamada por `Finance\Payables` (marcar pago, editar, excluir): só mexe em conta que tem boleto da conferência.
  - Ocorrência é calculada (`Occurrences::all()`), nunca gravada; o aceite do gestor (`AuditAcceptance`) vale para o `state` do fato e volta quando ele muda. Motivo de aceite ou liberação: `PurchaseSettings::validReason()`.
  - O atendimento lança (nota, boleto, destino de peça); aceitar, pagar, contestar, reabrir, empresas do grupo e DDA são do gestor. O perfil de quem fez fica gravado (`created_role`).
  - CNPJ da oficina = o das unidades ativas (`PurchaseSettings::workshopCnpjs()`); parâmetros em `config/oficina.php` `purchases` (Ajustes > Compras). CPF/CNPJ (inclusive CNPJ alfanumérico) sempre por `App\Support\Document` (`clean`, `isValid`, `format`); `<x-document-input letters>` aceita letras.
  - XML da nota fica comprimido em `purchase_invoices.xml_gz` (`longText`) e sai só pela rota com login.
- Importação dos artefatos: `App\Services\Import\ArtifactImport` (prévia = a importação inteira desfeita no fim; `legacy_id` "coleção:id" para não duplicar; registro já importado só ganha a baixa nova). Dados reais dos artefatos nunca entram no repositório (o repositório é público): testes só com dados inventados.
- Tela pesada e o que roda em toda tela (contador de Avisos no menu, `Orders\Inbox`): nada de consulta por OS ou por lançamento; leia em lote (`Profit::providerCosts()` e o `$providerCost` de `grossFor/realizedBy`, orçamentos/itens/apontamentos por `whereIn`).
- Classes de campo e botão compartilhadas: `$inputClass`, `$labelClass`, `$btnPrimary`, `$btnSecondary`, `$cardClass`. Não redefinir na tela.
- Janela: `<x-modal>`. CPF/CNPJ: `<x-document-input>`. Aviso: evento `toast`.
- Textos da interface em português do Brasil, com a linguagem da oficina (OS, orçamento, conferência, aceite). Cores: azul `brand` como destaque, grafite `plate` no cabeçalho, vermelho `stripe` só na faixa e nos alertas.
- Celular primeiro: botões com no mínimo 44 px de altura, nada de rolagem lateral em 320 px.

## Antes de entregar
- Rodar `vendor/bin/pint`, `php artisan test` e `npm run build:css`, este último se mudou classes nas views ou em `app/`. Commitar `public/css/app.css`.
- Testes com `RefreshDatabase`; telas testadas com `Livewire::test('pages::…')`.
- Commits em português.
- Deploy e backup: ver `README.md`. O último passo é sempre `php artisan sistema:conferir-deploy`, que tem que terminar em "Deploy conferido.", mais a tela Ajustes > Saúde do sistema toda verde.
