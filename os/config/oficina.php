<?php

/*
 * Padrões dos Ajustes. O que estiver gravado na tabela `settings` (tela Ajustes) vale mais que estes valores.
 * Textos jurídicos são MODELOS para revisão do advogado: nunca são linguagem jurídica definitiva.
 */
return [
    // Carros da frota Izi Car: até este valor (centavos) o Atendimento aprova; acima, só o gestor.
    'izi_approval_limit_cents' => 150000,

    // Nome do cliente "frota Izi Car" (os carros da frota entram nele sozinhos) e o WhatsApp de quem aprova lá.
    'izi_customer_name' => 'Izi Car Locadora',
    'izi_whatsapp' => null,

    // Data de virada (AAAA-MM-DD): dali para frente tudo é lançado no sistema e os relatórios de fechamento só
    // contam a partir dela. O Gabriel definiu a virada do mês, 1º de janeiro de 2027 (muda em Ajustes > Regras).
    'cutover_date' => '2027-01-01',

    // WhatsApp da oficina que aparece para o cliente no link do orçamento ("Falar com a oficina").
    // Em branco = usa o telefone da unidade.
    'workshop_whatsapp' => null,

    // Aceite pelo link: exigir a localização do aparelho. Desligado = o cliente assina mesmo sem permitir
    // (fica gravado "não autorizada").
    'link_geo_required' => false,

    // Validade do orçamento em dias, contada do recebimento pelo cliente (CDC art. 40, §1º).
    'budget_validity_days' => 10,

    // Garantia contratual padrão (além da legal). Km em branco = sem limite de km.
    'warranty_days' => 90,
    'warranty_km' => null,

    // Valor padrão do diagnóstico cobrado (centavos). Em branco = combinar caso a caso.
    'diagnosis_fee_cents' => null,

    // Conferência final por outra pessoa: ligado, quem apontou tempo na OS não confere o serviço dela.
    // Desligado enquanto a oficina tem dois mecânicos (decisão do Gabriel, dez/2026); ligar quando houver chefe de oficina.
    'final_check_independent' => false,

    // Cor da marcação de torque usada na oficina (vai no termo de garantia). Em branco até a oficina definir.
    'torque_mark_color' => null,

    // Financeiro 2b (Meta do mês e crédito a prazo). Em branco = "preencher": o gestor informa na tela Meta do mês.
    // Nada aqui é estimativa do sistema: imposto e maquininha vêm do contador e da proposta da maquininha.
    'finance' => [
        // Meta de faturamento do mês (centavos). O plano (docs/02) fala em degraus: o gestor define a do mês.
        'target_cents' => null,
        // Retirada desejada dos sócios por mês (centavos).
        'withdrawal_cents' => null,
        // Percentuais sobre o faturamento (9.5 = 9,5%).
        'tax_pct' => null,
        'card_fee_pct' => null,
        'reserve_pct' => null,
        // Margem de contribuição fixa (%). Em branco = calcular: 100 − custo medido das peças − imposto − maquininha − reserva.
        'contribution_margin_pct' => null,
        // Sábado nos dias úteis: 0 (não conta), 0.5 (meio dia) ou 1 (dia inteiro). O financeiro em Node usava 0.
        'saturday_weight' => 0,
        // Feriados que dependem da Páscoa em que a oficina fecha (os nacionais de data fixa sempre contam).
        'movable_holidays' => ['sexta_santa'],
        // Outros dias sem expediente (estaduais, municipais, pontes): datas AAAA-MM-DD.
        'extra_holidays' => [],
        // Saldo do banco/caixa num dia: a partir dele o sistema mostra o caixa.
        'cash_opening_cents' => null,
        'cash_opening_date' => null,
        // Crédito a prazo: trava o cliente com atraso acima destes dias (regra do controle financeiro, docs/03).
        'credit_lock_days' => 15,
        // "Atenção" quando o cliente já usou esta parte do limite (%).
        'credit_warning_pct' => 80,
    ],

    // Conferência de compras (Financeiro > Compras). Padrões do sistema anterior (Node); o gestor muda em
    // Ajustes > Conferência de compras. O CNPJ da oficina é o das unidades (Ajustes > Oficina e numeração).
    // Taxa de materiais (cola, estopa, limpa-contato…): linha "Materiais de oficina" no orçamento. Tudo em branco
    // = desligada; o gestor escolhe o modo e os valores em Ajustes > Insumos. Nunca supor valor nem percentual.
    'materials' => [
        'mode' => null,                 // 'fixo' ou 'percentual'
        'fixed_cents' => null,          // valor fixo por OS
        'percent_hundredths' => null,   // percentual da mão de obra × 100 (5% = 500)
        'cap_cents' => null,            // teto do percentual
    ],

    'supplies' => [
        // Limite pré-aprovado de insumos por OS (centavos): vai no orçamento como "Insumos até R$ X".
        // Em branco ou zero = desligado (todo insumo lançado na execução vira adendo). Muda em Ajustes > Insumos.
        // R$ 100,00: valor dado pelo Gabriel (dez/2026).
        'limit_cents' => 10000,
        // Aviso no orçamento quando não há limite: "poderá haver custo adicional entre X e Y". Em branco = sem aviso.
        'notice_min_cents' => null,
        'notice_max_cents' => null,
    ],

    'purchases' => [
        // OS a partir desta data entram no aviso "OS com custo de peça e nenhuma nota" (vazio = 1º dia do mês atual).
        'audit_since' => null,
        // Dias para dar destino (OS, estoque, uso interno) às peças de uma nota.
        'allocation_days' => 7,
        // Diferença aceita entre boleto e nota, em centavos (arredondamento).
        'tolerance_cents' => 5,
        // Avisa quando o preço unitário passa disto (%) sobre a mediana das últimas compras do mesmo item.
        'price_alert_pct' => 15,
        // Avisa a parcela da nota sem boleto quando faltam estes dias (ou menos) para vencer.
        'invoice_without_slip_days' => 5,
        // Boleto a partir deste valor (centavos) cuja nota veio por XML do atendimento pede a consulta do gestor no portal.
        'xml_check_cents' => 200000,
        // Prazo combinado (dias) para a empresa do grupo devolver o que a oficina pagou por ela.
        'group_return_days' => 30,
    ],

    // Textos dos termos (Ajustes > Textos). São modelos: a oficina edita na tela. Os trechos entre colchetes
    // ([descrever]) ainda estão em branco e saem assim até serem preenchidos.
    'texts' => [
        'warranty' => "Garantia contratual de {dias} dias{km}, além da garantia legal prevista no Código de Defesa do Consumidor, contada da entrega do veículo.\nCobertura: [descrever].\nExclusões: [descrever].\nMarcação de torque: os fixadores trabalhados são marcados com tinta {cor_torque}; marca rompida indica intervenção de terceiros.\nReaperto das rodas: recomendamos voltar à oficina entre 50 e 100 km após a troca ou remoção de rodas (sem custo).\nComo acionar: [descrever].",
        'pickup' => 'Declaro que recebi o veículo descrito nesta OS, conferi o checklist de saída e as fotos de entrada e saída, e recebi as orientações de garantia.',
        'entry' => 'Declaro que o veículo foi recebido no estado registrado nesta vistoria (fotos, avarias, combustível, quilometragem, objetos e acessórios).',
        'approval' => 'Autorizo a execução dos serviços e a aplicação das peças descritas neste orçamento, nas condições informadas. Serviços ou peças não previstos só serão executados após nova autorização.',
        'supplies_limit' => 'Insumos (parafusos, abraçadeiras, conectores e similares): até {valor} já ficam aprovados com este orçamento e só são cobrados se forem usados.',
        'supplies_notice' => 'Poderá haver custo adicional entre {de} e {ate} referente a parafusos, abraçadeiras e outros materiais de consumo, sempre com a sua aprovação antes.',
        'test_drive' => 'O cliente está ciente de que o veículo irá rodar estritamente para os testes necessários ao serviço.',
        'link_geo' => 'Ao aprovar, o seu aparelho pode pedir para informar a localização. Ela fica registrada junto com a assinatura, só como comprovação de que foi você quem aprovou.',
        'privacy' => 'Aviso de privacidade: [quem trata os dados, para quê, com quem compartilha, por quanto tempo e como falar com a oficina].',
    ],
];
