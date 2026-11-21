# fnControl v1.3.0-pl1 — Carregar por leitura dos paletes (celular)

- **Version:** `1.3.0-pl1` · **Requires:** `1.2.7-pl25` · **Migration:** nenhuma (usa `pallets.scanned_*`/`scan_seq`/`scan_source` e `scan_events`, que já existem no schema)
- Autor: Claude. Revisão: ChatGPT. Primeira PL da 1.3.0 "Doca".

## Fluxo
1. Carregamento → **Ler paletes** no envio (link novo na linha, também no refresh automático).
2. `index.php?p=loading-scan&sh=…` (permissão `loading.confirm`): botão **Ligar câmera** (iPhone: Safari pede permissão), lista dos paletes (Lido / Falta), contador X / Y.
3. Cada QR lido vai para `p=loading-scan-api` (POST, `loading.confirm`, CSRF). Resposta na hora com cor, som e vibração (vibração não existe no iOS):
   - `ok` · `duplicate` (já lido) · `wrong_shipment` (mostra o SH do outro envio, em vermelho, "PARE") · `invalid` (QR que não é do fnControl) · `invalid_token` (código não confere com a assinatura HMAC da etiqueta) · `unknown` · `void` (palete retirado numa correção) · `not_pending` (envio já carregado/cancelado).
4. Com todos lidos, a câmera desliga e aparece **Confirmar carregamento** (transportadora pré-selecionada com a planejada, outra, placa). Usa o mesmo `loading-save` / `mark_loaded()` do diálogo — mesmas regras, histórico e permissão.

## Detalhes
- **Leitura:** `public/assets/vendor/jsQR.js` (jsQR 1.4.0, Apache-2.0, sha256 `bc40c8a1…0859`, conferido: sem rede/DOM/eval; testado com etiqueta real do fnControl). Quadros reduzidos a 640 px, ~5 leituras/s, o mesmo código é ignorado por 2,5 s.
- **Etiqueta danificada:** digitar o número do palete ("3") ou o código completo. Sem assinatura → só aceito como `manual` e fica `scan_source='manual'`. Pela câmera, código sem assinatura é recusado.
- **Rede instável:** cada leitura tem um `client_event_id` (UUID); repetir o envio não conta duas vezes (`scan_events.client_event_id` é UNIQUE).
- **Registro:** toda tentativa vai para `scan_events` (quem, quando, resultado, SH esperado/encontrado; `device_id` guarda `camera`/`manual`). O primeiro OK grava `pallets.scanned_at/by`, `scan_seq` (ordem) e `scan_source`. Os detalhes do envio já mostram "lido em / por".
- **Câmera:** liberada **só na página Ler paletes** (`Permissions-Policy: camera=(self)` enviado apenas em `p=loading-scan`); todas as outras páginas continuam com `camera=()`. Desliga sozinha ao trocar de aba/bloquear a tela. Nenhuma imagem sai do celular: só o texto do QR vai para o servidor.
- A leitura é opcional: o botão "Carregar" de sempre continua igual.

## Correções da revisão do ChatGPT (1ª rodada)
1. **Idempotência presa ao conteúdo:** reusar um `client_event_id` só devolve o resultado anterior se SH, usuário, origem (camera/manual) e código forem os mesmos; senão a leitura é recusada (sem "ok" falso).
2. **Digitação perdida durante outra leitura:** as leituras agora entram numa **fila** e são enviadas em ordem; nada é descartado. Sem rede, o item fica na fila com o mesmo id e é reenviado a cada 3 s (o servidor não conta duas vezes).
3. **Câmera ligada com tudo lido:** desliga sempre que `lidos ≥ total`, qualquer que seja o resultado da última leitura (ex.: `duplicate` de um reenvio).
4. **Corrida ao ligar a câmera:** estado `starting` impede duas aberturas; se a página foi escondida (ou a leitura terminou) enquanto o iPhone pedia permissão, o stream é descartado.
5. **Câmera só na página de leitura:** ver "Câmera" acima.

## Correção da revisão do ChatGPT (2ª rodada)
- A API respondia 422 para qualquer erro, e o JS descarta 4xx: um deadlock ou queda do banco fazia a leitura sair da fila sem ser gravada. Agora `ScanRequestException` (id inválido ou reusado com outros dados) → **422** (definitivo); qualquer outra falha → **503** + `Retry-After: 3`, e o JS mantém a leitura na fila e reenvia com o mesmo `client_event_id`.

## Correção da revisão do ChatGPT (3ª rodada)
- `csrf_check()` responde 419 antes da API, e o JS descartava 4xx. Agora: **419** → busca um token novo em `p=csrf-token` (GET, `require_login`, JSON `no-store`) e reenvia **a mesma** leitura (mesmo id). **Sessão encerrada** (resposta não-JSON, página de login) → a leitura fica na fila, aparece "Sua sessão terminou…" e o envio é tentado de novo a cada 5 s (depois de entrar de novo em outra aba, segue sozinho). A fila fica no `sessionStorage`, então recarregar a página também não perde leituras.

## Correção da revisão do ChatGPT (4ª rodada)
- A fila guardada não estava presa ao usuário: com a sessão de A encerrada e B entrando no mesmo navegador, as leituras de A seriam gravadas como B. Agora a fila é guardada **por envio e por usuário**, cada item leva o login de quem leu, e o envio manda `expected_user`; se a sessão atual for de outra pessoa, a API responde **409 sem gravar nada** e o item continua guardado até quem leu entrar de novo ("Estas leituras foram feitas por outro usuário…"). `p=csrf-token` também devolve o login, e o token só é trocado se for o mesmo usuário.

## Correção da revisão do ChatGPT (5ª rodada)
- A chave `'…'+SH+'-'+login` podia colidir (`ABC-1`+`xx` = `ABC`+`1-xx`) e o item de outro usuário era retirado da fila. Agora a chave é `encodeURIComponent(JSON.stringify([SH, login]))` (sem ambiguidade) e itens de outro usuário ficam guardados intactos: nunca enviados, nunca apagados.

## Correção da revisão do ChatGPT (6ª rodada)
- **Erro real introduzido na 5ª rodada:** o comentário da chave ficou na mesma linha da declaração `let queue=[],foreign=[];`, que virou comentário. A página de leitura quebrava ao abrir (`ReferenceError`). A checagem de sintaxe não pegava porque o arquivo continuava válido.
- Corrigido, e novo teste que **executa** o script no Node com uma página simulada (`tests/v130pl1_scan_js_runtime_test.php` + `tests/js/loading_scan_runtime.js`): inicia sem erro, envia uma leitura digitada com `expected_user` e CSRF, e mantém intacto (sem enviar) o item de outro usuário. Conferido: rodando contra o pacote com o defeito, o teste falha com exatamente esse `ReferenceError`.
- Revisei os outros trechos com comentário na mesma linha nos arquivos JS/PHP alterados: nenhum outro caso.

## Testes
- `v130pl1_scan_integration_test.php` (SQLite real + `pallet_token()` real: 14 cenários de leitura + 3 de reuso de id, ordem, idempotência, registro; rota/permissão/CSRF; política da câmera; textos EN/PT/NL).
- Contratos atualizados de propósito: `v126_page_setup_changelog_test.php` e `v127pl21_changelog_test.php` (Novidades agora começa na 1.3.0).
- Suíte: 95/95.
