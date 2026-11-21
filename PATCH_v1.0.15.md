# fnControl v1.0.15 — Acabamento e consistência

**Base:** 1.0.14  
**Nova versão:** 1.0.15  
**Requires:** 1.0.14  
**Migrações:** nenhuma (`migrations: []`)  
**Exclusões:** `app/data/schema.sql` (`delete: ["app/data/schema.sql"]`)

## Alterações
1. Painel: removido o caractere `>` solto; consulta de transportadoras agora retorna `NULL` para transportadora vazia e a interface exibe `t('to_define')` traduzido.
2. Envios: cabeçalho da tabela oculto no modo cartão abaixo de 900 px; filtros reorganizados em duas colunas/linhas, com rótulos de data e sem corte do texto.
3. Seletor de idioma: separadores verticais `EN | PT | NL`, alinhados ao centro do texto.
4. Usuários: painel “Adicionar usuário” fechado por padrão.
5. Novo CMR: CTN e peso aparecem como `—` enquanto os campos estiverem vazios.
6. Prévia de impressão CMR/Labels: botão desativado após envio e texto alterado para “Gerando…” no idioma ativo.
7. Removido `app/data/schema.sql`; `sql/schema.sql` permanece como schema canônico. Nenhuma referência ativa ao arquivo removido.
8. Upload: `public/.user.ini` define `upload_max_filesize=32M` e `post_max_size=33M`. A tela do atualizador lê os limites efetivos de PHP e a validação do ZIP usa o mesmo limite.
9. Usuários: permissões personalizadas carregadas com uma única consulta, eliminando a consulta por usuário.
10. Rótulos visíveis adicionados aos dois filtros de data em Envios e aos campos Papel e Senha temporária em Usuários.

## Arquivos incluídos
- `CHANGELOG.md`
- `CHECKSUMS.sha256` — hashes da árvore completa instalada.
- `PATCH_v1.0.15.md`
- `VERSION`
- `app/core/helpers.php`
- `app/core/render.php`
- `app/core/system_updates.php`
- `app/views/dashboard.php`
- `app/views/new.php`
- `app/views/shipments.php`
- `app/views/system-update.php`
- `app/views/users.php`
- `lang/en.php`
- `lang/nl.php`
- `lang/pt.php`
- `public/.user.ini`
- `public/assets/app.css`
- `public/assets/app.js`
- `public/index.php`
- `manifest.json`

## Testes executados
- `php -l` em todos os 48 arquivos PHP: aprovado.
- `node --check public/assets/app.js`: aprovado.
- Busca de referências a `app/data/schema.sql` no código e documentação ativa: nenhuma referência encontrada; arquivo declarado em `delete`.
- Verificação de configuração `.user.ini`: 32M / 33M.
- Verificação dos hashes SHA-256 do pacote e da árvore completa.
- Confirmado que `migrations` está vazio e `requires` é `1.0.14`.

## Testes funcionais pendentes em homologação
1. Painel com envios com e sem transportadora, nos três idiomas.
2. Envios em viewport de 899 px, 768 px, 390 px e 320 px; verificar cartões, filtros e textos completos.
3. Seletor EN | PT | NL em desktop e mobile.
4. Usuários: painel fechado inicialmente; criação, troca de papel, reset de senha e permissões.
5. Novo CMR: CTN/peso vazios, preenchidos com zero e preenchidos com valores positivos.
6. Prévia CMR e Labels: clicar uma vez, confirmar botão desativado e evento de impressão registrado.
7. Atualizador: após o PHP-FPM aplicar `.user.ini`, confirmar que a tela mostra 32 MB e validar upload de ZIP de teste.
8. Confirmar a exclusão de `app/data/schema.sql` pelo atualizador e integridade pós-update.

**Limitação:** não foram executados testes de navegador, MariaDB, impressão física nem aplicação real do ZIP no atualizador nesta sessão.
