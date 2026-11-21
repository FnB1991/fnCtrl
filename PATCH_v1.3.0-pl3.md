# fnControl v1.3.0-pl3 — Carregamento com um botão, avisos de leitura, cancelar, referências

- **Version:** `1.3.0-pl3` · **Requires:** `1.3.0-pl2` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT. Pedidos do usuário depois de instalar a pl2 + revisão das telas no navegador.

## 1. Carregamento: um botão só, **Iniciar**
- "Carregar" + "Ler paletes" viraram **Iniciar** (lista e auto-refresh), que abre a página de carregamento.
- Na página: ler os paletes e/ou confirmar. A confirmação fica sempre disponível; se faltar palete, exige marcar **"Carregar mesmo assim: X palete(s) sem leitura"**, e o histórico registra "Loaded with unscanned pallets (X de Y)".

## 2. Aviso a cada leitura
- Aviso **grande por cima da câmera**: ✓ verde (1,2 s), ! laranja ou ✗ vermelho com o texto (2,6 s). Com a câmera desligada (digitação), o aviso aparece como faixa fixa embaixo da tela.
- A linha de status foi para **cima** da câmera e fica presa no topo ao rolar (antes ficava embaixo do vídeo, fora da tela no celular).
- Indicador "Câmera ligada · procurando QR…".
- Som no iPhone: o `AudioContext` é retomado depois do toque em Ligar câmera (iOS bloqueia som sem toque). O iPhone não vibra pelo navegador.

## 3. Cancelar carregamento
- Botão **Cancelar carregamento** → diálogo próprio ("Continuar lendo" / "Sim, cancelar") → `p=loading-scan-reset` (POST, `loading.confirm`, CSRF) volta os paletes lidos para "falta" (só se o envio ainda estiver pendente), registra "Loading scan cancelled" no histórico e volta para a lista. As leituras continuam em `scan_events`. A fila local é apagada.

## 4. Correções vistas na revisão das telas
- **Novo CMR, referência espremida (bug da pl2):** ao tirar o número, a caixa ficou numa coluna de 20 px. Grade refeita (referência | PO quando Amazon | ×). Conferido no navegador: as três referências com largura total e +1 (…0011, …0012, …0013).
- Caixa "Etiqueta danificada" alinhada com o botão Adicionar.
- Textos do logo ainda diziam "PNG, JPEG ou SVG" → "PNG ou JPEG".

## Padrões de desenvolvimento (CLAUDE.md + `composer test`)
- `CLAUDE.md` na raiz: `strict_types` obrigatório, tipagem forte, PSR-12 no código novo (sem reformatar o antigo em massa), composição em vez de herança, e rodar `composer test` antes de concluir qualquer tarefa; mais as regras de segurança e convenções do projeto.
- `composer.json` (sem dependências) com o script `test` → `bin/run-tests.php`: `php -l` em todo o PHP, a suíte `tests/` (com uma nova tentativa para o teste instável da manutenção) e PHPStan/Pest quando `vendor/bin/phpstan` / `vendor/bin/pest` existirem. Sai com código 0 só se tudo passar.
- `phpstan.neon` + `phpstan-bootstrap.php` prontos (nível 1; sem autoload, por isso `scanDirectories: app/core, app/Lib`). O `composer.json` já declara `require-dev: phpstan/phpstan ^2.3` (o servidor já tem o PHPStan 2.3.7 instalado). Depois de instalar esta PL: `composer update --lock` (só atualiza o hash do lock) e `composer test`.
- `declare(strict_types=1)` nos 3 arquivos que faltavam (`app/views/not-found.php` e 2 testes).
- Não vão para o navegador: o site serve só `public/`.

## Revisado no navegador (sem problema)
- Painel, Envios (data inteira), Clientes (botão Checar clientes com contagem), Checar clientes, Configurações (selo verde Disponível), Ajustes de página.

## Correções da revisão do ChatGPT (1ª rodada)
1. **Regra só no HTML:** agora é do servidor, dentro de `mark_loaded()` (vale para qualquer caminho, inclusive POST direto): depois do lock e antes do UPDATE, conta os paletes ativos; se faltar leitura e não vier `confirm_incomplete=1`, recusa ("X palete(s) ainda não foram lidos…"). A página de detalhes do envio também passou a usar **Iniciar** (não há mais um segundo formulário de carregar).
2. **Cancelar × leitura em andamento:** o cancelamento bloqueia novas leituras, desliga a câmera e **espera a requisição que já saiu** antes de enviar o reset; só então limpa a fila.
3. **Histórico depois do commit:** "Loaded with unscanned pallets" agora é gravado dentro da mesma transação de `mark_loaded()`, antes do commit.

## Testes
- Novo `v130pl3_loading_flow_test.php` (SQLite: cancelar zera só envio pendente e grava histórico; recusa envio já carregado).
- `v130pl1_scan_integration_test.php`: a confirmação agora fica sempre visível (não é mais revelada ao completar).
- Novo `v130pl3_mark_loaded_rule_test.php`: executa o `mark_loaded()` real no SQLite (recusa sem confirmação, aceita com ela e grava os dois eventos, sem pendência não exige nada).
- Suíte: 99/99. `v127pl21_translation_placeholders_test.php` ajustado (sobrou só a confirmação de cancelar na página do envio).
