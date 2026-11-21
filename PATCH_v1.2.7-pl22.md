# fnControl v1.2.7-pl22 — Segurança e privacidade

- **Version:** `1.2.7-pl22` · **Requires:** `1.2.7-pl21` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT.

## 1. Página de Privacidade (AVG/GDPR art. 13)
- Nova `public/privacy.php`, pública (sem login), EN/PT/NL, mesmo visual do login: dados guardados, finalidade, cookies (só necessários), serviços externos, retenção e direitos (Autoriteit Persoonsgegevens).
- Serviços externos descritos como o código faz: endereço → OpenStreetMap (Nominatim); só país + número de IVA → VIES, que devolve os dados cadastrados; Cloudflare processa IPs.
- Link "Privacidade" no rodapé do login e do app.

## 2. "Lembrar este computador" desmarcado
- A caixa no passo do 2FA vem desmarcada, com a dica "Só em um computador que apenas você usa" (ligada por `aria-describedby`).

## 3. IP no histórico apagado após 90 dias
- `history_ip_cleanup()` (helpers.php) zera `history.ip_address` com mais de 90 dias e também tira o `IP=...` que eventos antigos de "Login blocked" tinham no texto `details`. O registro em si fica. Novos "Login blocked" não copiam mais o IP para `details` (ele já fica na coluna `ip_address`).
- Todas as regras de retenção em `privacy_housekeeping()`: tentativas de login 30 dias, dispositivos lembrados vencidos, IPs 90 dias. A limpeza do histórico roda **no máximo uma vez por dia** pelo tráfego normal, tanto no login quanto em qualquer acesso logado (`privacy_housekeeping_daily`, marcador `privacy_housekeeping_at`), e pelo cron opcional `bin/fncontrol-housekeeping.php` (cobre dias sem uso). No login continua só o DELETE barato das tentativas de 30 dias.
- A limpeza do texto percorre todos os registros vencidos em lotes de 500 (cursor por id) até acabar; não fica mais limitada a 500 por execução.

## 4. SH manual sem números queimados
- `sh_manual_next(PDO $pdo)` agora roda **dentro** da transação do envio, depois do `GET_LOCK`, e não faz commit sozinho. Se o salvamento falhar, o contador volta junto (antes o número era consumido mesmo com erro). Recusa rodar fora de transação (`LogicException`).

## 5. 2FA obrigatório para admin
- Novo ajuste `admin_2fa_required` (padrão ligado; Ajustes → Sistema). Admin sem 2FA é levado para a página de senha/2FA com aviso até ativar; `keepalive` e `session-status` continuam funcionando. Admin não consegue desativar o 2FA enquanto o ajuste estiver ligado.
- Só vale quando o servidor consegue de fato guardar as chaves do 2FA: sodium **e** `totp_encryption_key()` criando/lendo `storage/secrets/totp.key` (`totp_storage_available()`). Se não conseguir, o admin não é bloqueado e recebe um aviso uma vez por sessão (`admin_2fa_unavailable`).
- Se o estado do 2FA não puder ser lido (colunas ausentes), falha fechada: o admin vai para a página de senha/2FA; a página Atualizar banco de dados continua acessível para corrigir. Recuperação de celular perdido: `bin/fncontrol-2fa-reset.php`.
- **Chave do 2FA perdida ou ilegível com contas que já têm 2FA:** nenhum código pode ser aceito. O login agora mostra a mensagem `totp_key_unavailable_login` (não é erro do usuário, não conta como tentativa falha, registra "2FA key unavailable" no histórico) com o procedimento: restaurar `storage/secrets/totp.key` do backup ou rodar `php bin/fncontrol-2fa-reset.php <login>` e configurar o 2FA de novo. Com a chave indisponível a política obrigatória fica desligada, então depois do reset o admin entra e vê o aviso.

## 6. Erro 404 de verdade
- Endereços que não existem (`/wp-login.php`, `/.env`, `/qualquer`) recebiam a tela do app com status 200. Agora `index.php` responde 404 com uma página mínima (sem login, sem menu, `noindex`) quando o caminho não é `/` ou `/index.php`.

## 7. Logo só PNG/JPEG
- Upload do logo do sistema aceita só PNG e JPEG, e confere se a imagem abre (`getimagesize`). O sanitizador de SVG por regex saiu. Logos SVG já gravados continuam sendo servidos com CSP `sandbox`.

## 8. Atualizações assinadas (opcional)
- Se `config.php` tiver `'updates' => ['public_key' => '<base64 Ed25519>']`, todo pacote precisa de `manifest.sig` (assinatura do `manifest.json`, que já tem o SHA-256 de cada arquivo). Sem chave configurada, nada muda.
- Ferramenta `bin/fncontrol-update-sign.php` (`keygen`, `sign`, `verify`) para usar **no seu computador**; a chave secreta nunca vai para o servidor.
- A página Atualizações mostra se a assinatura está ligada ou desligada.

## Correções da revisão do ChatGPT (1ª rodada)
1. 2FA fail-open com colunas ausentes → agora falha fechada.
2. Risco de trancar o admin com sodium OK mas chave ilegível → política só ativa se a chave puder ser usada, com aviso.
3. Texto do VIES invertido → corrigido nos 3 idiomas.
4. IP em `details` e limpeza dependente de login → limpeza do texto, rotina diária e cron.

## Correções da revisão do ChatGPT (2ª rodada)
1. Admin com 2FA ativo e chave indisponível ficava sem saída → mensagem de recuperação no login + procedimento (backup da chave ou reset por CLI).
2. Limpeza do histórico em todo login → limitada a uma vez por dia também no login.
3. Limite de 500 registros por execução → loop em lotes até terminar.

## Correção da revisão do ChatGPT (3ª rodada)
- O evento "2FA key unavailable" podia ser gravado a cada POST durante os 5 minutos da etapa 2FA. Agora é gravado no máximo uma vez por tentativa de login (marca na sessão `pending_2fa`) e uma vez a cada 5 minutos por login (consulta no histórico). A tentativa continua fora da contagem de falhas.

## Correção da revisão do ChatGPT (4ª rodada)
- A consulta + gravação do evento "2FA key unavailable" agora roda sob `GET_LOCK('fnc_2fa_keylog_<sha256 do login>', 2)`, liberado no `finally`. Duas sessões em paralelo não gravam em dobro. Se o lock não vier ou a consulta falhar, **não grava** (antes gravava).

## Testes
- Novos: `v127pl22_security_integration_test.php` (SQLite real: SH com rollback, IP 90 dias na coluna e no texto, rotina diária, lote de 1203 registros, limpeza no login só 1x/dia, política de 2FA com chave indisponível e colunas ausentes) e `v127pl22_privacy_updates_test.php` (textos EN/PT/NL, links, 404 com 12 caminhos, logo, assinatura com zips reais e a ferramenta CLI).
- Ajustados: `settings_svg_sanitization_test.php` e `csp_inline_handlers_test.php` (sem SVG), `admin_view_action_test.php` (stubs novos).
- Suíte: 90/90.
