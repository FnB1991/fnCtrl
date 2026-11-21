# fnControl v1.0.11 — Atualizador Web + Integridade

**Base:** v1.0.10 instalada e verificada  
**Versão:** 1.0.11  
**Tipo:** pacote completo para instalação manual  
**Banco de dados:** nenhuma migration nova; não executar Atualizar banco por causa deste pacote.

## Incluído nesta primeira parte

- `?p=system-update`: acesso somente Admin; upload ZIP até 50 MB; validação de ZIP/manifest/versão/SHA-256/caminhos/lista completa de arquivos; plano antes de aplicar; reconfirmação de senha e checkbox; trava exclusiva; modo manutenção; backup de arquivos e dump SQL; staging fora de `public/`; substituição por arquivo temporário + `rename()`; VERSION por último; execução de migrations declaradas; OPcache reset; verificação SHA pós-instalação; histórico e limpeza de backups com mais de 90 dias.
- Reversão da última atualização, com senha Admin. A reversão restaura arquivos e VERSION, mas não desfaz migrations SQL.
- `?p=integrity`: somente leitura, Admin; compara app/, public/ e lang/ com o baseline CHECKSUMS guardado em storage/updates após cada atualização; exibe PHP, OPcache, validate_timestamps, usuário do processo e permissões.
- `storage/updates/.htaccess` é criado automaticamente com `Require all denied` e `Options -Indexes`. Nenhum conteúdo de storage é distribuído no ZIP.
- Rota desconhecida agora retorna 404 traduzido (EN/PT/NL).
- Menu inferior inclui “More” para Clientes, Transportadoras e telas Admin.
- Removidos os cabeçalhos PHP duplicados X-Content-Type-Options e Referrer-Policy; Nginx continua responsável por enviá-los.

## Arquivos principais alterados

- `app/core/system_updates.php` — motor de validação, staging, backup, aplicação, rollback, histórico e integridade.
- `app/core/bootstrap.php` — inclusão do motor e bloqueio de manutenção para usuários não administradores.
- `app/core/render.php` — navegação Admin e menu inferior “More”.
- `app/views/system-update.php` — tela de atualização e reversão.
- `app/views/integrity.php` — relatório de integridade/runtime.
- `app/views/not-found.php` — página 404.
- `public/index.php` — rotas novas e fallback 404.
- `lang/en.php`, `lang/pt.php`, `lang/nl.php` — traduções das telas novas.
- `public/assets/app.css` — estilos do menu e cartões de integridade.
- `VERSION`, `CHANGELOG.md`, `CHECKSUMS.sha256`, `manifest.json`.

## Segurança e limites

- O ZIP nunca é extraído na raiz; os arquivos são lidos individualmente e preparados em `storage/updates/staging/`.
- Rejeita `..`, caminhos absolutos, barras invertidas, caracteres de controle, `config.php`, `storage/`, `install.lock`, links simbólicos, arquivos não listados e hashes divergentes.
- O pacote exige `requires` exatamente igual ao VERSION instalado.
- A falha na cópia de arquivos tenta restaurar automaticamente os arquivos e VERSION anteriores. Uma falha de migration para o processo, registra o erro e mantém o modo de manutenção; o SQL não é revertido automaticamente.
- O dump usa o mecanismo existente `migration_backup()`.
- O servidor precisa ter a extensão PHP `ZipArchive` habilitada.

## Instalação manual inicial

1. Faça backup externo do banco e da pasta do site.
2. Extraia o conteúdo deste ZIP diretamente na raiz do site com `unzip -o`, preservando os caminhos. Não extraia para uma pasta externa.
3. Confirme `VERSION` = `1.0.11`, abra `?p=integrity` como Admin e confirme o baseline. A pasta `storage/updates/` e sua regra `.htaccess` serão criadas quando o atualizador for aberto.

## Testes previstos para homologação

Os testes abaixo estão documentados, mas **não foram executados neste ambiente**: o PHP CLI disponível não tem a extensão `ZipArchive`, e não há conexão com o MariaDB nem com o navegador/servidor de produção nesta sessão.

| Teste | Procedimento | Resultado esperado | Execução nesta sessão |
|---|---|---|---|
| Hash errado | Alterar 1 byte de um arquivo do ZIP sem atualizar o SHA-256 no manifest | Recusado antes de alterar arquivos | Não executado: ZipArchive ausente |
| Caminho `../config.php` | Inserir entrada no ZIP/manifest com caminho de traversal | Recusado antes de alterar arquivos | Não executado: ZipArchive ausente |
| `requires` errado | Enviar pacote com requires diferente do VERSION instalado | Recusado antes de alterar arquivos | Não executado: ZipArchive ausente |
| Update OK | Enviar o ZIP de teste v1.0.11 → v1.0.11-test | Plano, confirmação de senha, backup, aplicação e VERSION atualizada | Não executado: ZipArchive/MariaDB ausentes |
| Falha simulada | Em homologação, tornar um destino não gravável após validação ou simular erro de rename | Rollback automático de arquivos e VERSION; evento no Histórico | Não executado |
| Reverter | Usar Reverter última atualização com senha Admin | Arquivos e VERSION anteriores restaurados; aviso de migrations não revertidas | Não executado |
| Integridade | Alterar um arquivo em app/ e abrir Integridade | Arquivo aparece como alterado | Não executado no navegador |

**Verificações locais executadas:** `php -l` em todos os arquivos PHP de app/, public/ e lang/; auditoria estática dos formulários POST e CSRF; verificação SHA-256 do conteúdo empacotado e da estrutura do ZIP.

## Observação

Esta é a primeira parte do v1.0.11, dedicada ao atualizador e à integridade. Os demais itens funcionais de interface, confirmação de ações, transportadora no carregamento, histórico de impressão e painel ficam para a próxima entrega incremental, agora usando o formato de manifest introduzido aqui.
