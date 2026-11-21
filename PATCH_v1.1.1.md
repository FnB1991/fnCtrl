# fnControl 1.1.1 — Administração

**Requires:** `1.1.0-pl3`  
**Version:** `1.1.1`  
**Patch type:** incremental  
**Database migrations:** `013_roles_user_admin.sql`, `014_user_sessions_maintenance.sql`

## Implementado

### 2.1 Dados

- Criadas as tabelas `roles` e `role_permissions`, com as funções de sistema `admin`, `operator` e `viewer` e suas permissões padrão.
- `users.role` passa de `ENUM` para `VARCHAR(40)` por alteração condicional, preservando os valores existentes.
- `users.deleted_at` é adicionada condicionalmente.
- Criada `user_sessions` para registrar e revogar sessões individuais; adicionadas as configurações de modo manutenção, mensagem e contador global de sessões.
- O schema consolidado de novas instalações já contém as mesmas estruturas e sementes.

### 1. Usuários

- Tabela reorganizada nas seis colunas Login, Nome, Função, Status, Último login e Ações; em telas menores, as linhas viram cartões.
- Edição carregada sob demanda em um único `<dialog>`, com abas Dados e Permissões.
- Função e status são protegidos na edição do próprio usuário; as permissões próprias não podem ser alteradas.
- Exceções individuais exibem o padrão da função em modo somente leitura, permitem personalização e restauração do padrão.
- Senha temporária é gerada e mostrada uma única vez; a troca é exigida no próximo login.
- Exclusão é anonimização: desativa a conta, altera o login para `deleted-<id>`, limpa o hash e as exceções, encerra sessões e grava `deleted_at`. A confirmação exige o login exato. Histórico anterior não é reescrito.
- A exclusão da própria conta e a remoção/desativação do último Admin ativo são recusadas no servidor. Contas excluídas ficam ocultas por padrão e podem ser exibidas pelo filtro.
- Tentativas recentes e desbloqueio continuam disponíveis, com controles padronizados.

### 2.2 Matriz de funções e permissões

- Nova aba com permissões agrupadas por módulo e colunas para Admin, Operador, Visualizador e funções personalizadas.
- Coluna Admin sempre marcada, cinza e desativada. Funções de sistema não podem ser renomeadas ou excluídas.
- Criação de função com nomes EN/PT/NL e cópia de permissões de Operador, Visualizador ou nenhuma; funções personalizadas podem ser renomeadas e excluídas somente quando não atribuídas.
- Gravação em lote, histórico de alterações e aplicação das dependências tanto no cliente quanto no servidor.
- `can()` agora calcula o acesso efetivo a partir de `role_permissions` mais exceções de `user_permissions`; Admin continua tendo acesso total.
- Restrições de Admin e `admin.*` são verificadas no servidor, não apenas ocultadas na interface.

### 3. Banco de dados

- Caixa de confirmação alinhada ao texto; botões de backup e migração lado a lado, com 44 px.
- Com zero migrações pendentes, o botão fica desativado e mostra “Nenhuma migração pendente”.
- A confirmação abre somente após clique e apresenta a lista de migrações.

### 4. Modo manutenção manual

- Card em Atualizações com estado, mensagem opcional e ativação/desativação mediante senha do Admin.
- Ativar incrementa o contador global de sessões; sessões não-Admin são revogadas na próxima requisição e Admin permanece autorizado.
- Páginas comuns redirecionam para a tela de manutenção; requisições AJAX/JSON recebem HTTP 503 com mensagem traduzida.
- A tela de manutenção mantém logo e título, mostra a mensagem opcional e oferece o link discreto de acesso do administrador. Durante a manutenção, o login aceita somente Admin.
- O modo manual usa o mesmo `storage/updates/maintenance.flag` do atualizador. O fluxo de saída do atualizador permanece disponível.
- Ativar e desativar são registrados no Histórico.

### 5. Ajustes

- Preview da etiqueta mostra `WEIGHT / PALLET (AVG)`, igual ao PDF.
- Ações de usuários usam os controles compactos de 36 px e os controles normais de 44 px; em telas menores, as ações dos cartões mantêm 44 px.

## Critérios de aceite — seção 6

| # | Testado aqui | Pendente em produção |
|---|---|---|
| **1. Usuários** | View executada com PDO simulado; seis colunas verificadas. Chromium em 1280/768/390 px: sem overflow horizontal da página; cartões em 768/390 px. | Conferir a tabela com o volume real de usuários e a largura real do conteúdo após a sidebar. |
| **2. Janela Editar** | View e ações executadas com PDO simulado. Edição de dados, exceções, restauração, dependências e senha temporária verificadas. Tentativas de alterar a própria função/permissões e editar Admin sem ser Admin foram recusadas no servidor. | Validar com contas reais de Admin e não-Admin e conferir a experiência de erro/sucesso no navegador de produção. |
| **3. Excluir** | Ação executada com PDO simulado: anonimização, `active=0`, hash vazio, `deleted_at`, remoção de permissões/sessões e evento de Histórico verificados. Exclusão própria e último Admin recusados. | Confirmar a preservação dos eventos antigos e a revogação de todas as sessões de um usuário real. |
| **4. Matriz** | Views e ações executadas com PDO simulado: três funções de sistema, função personalizada, criar/renomear/excluir, bloqueio quando atribuída, dependências e permissões efetivas verificadas. Admin desativado e sempre marcado. | Validar a matriz com as funções e atribuições reais do banco de produção. |
| **5. `users.role`** | Migração 013 inspecionada: verifica o tipo antes de alterar para `VARCHAR(40)`, não reescreve os valores existentes, e usa criação/seed idempotentes. Schema de instalação nova inclui as estruturas. Contrato estático das migrações 013/014 aprovado. | Executar 013 e 014 duas vezes no MySQL de produção e confirmar por consulta que todos os valores de `users.role` foram preservados. Este ambiente não possui driver PDO de MySQL. |
| **6. Banco de dados** | View e ações executadas com PDO simulado. Chromium verificou botão desativado com zero pendentes e confirmação fechada até o clique quando há migrações. | Executar backup e migrações reais em produção e conferir os snapshots antes/depois. |
| **7. Manutenção** | View e ações executadas com PDO simulado. Funções reais de revogação/autorização testadas com PDO simulado: sessão de Operador revogada por versão, linha de sessão ausente revogada, Admin preservado, páginas diretas redirecionadas e AJAX recebeu 503. Login de manutenção e modo Admin-only renderizados. | Testar com dois navegadores reais, observar o Operador ser retirado na próxima requisição, confirmar login Admin, 503 via servidor HTTP e reabertura após desativar. |
| **8. Preview** | Regressão verifica o texto exato `WEIGHT / PALLET (AVG)` no preview da etiqueta. | Conferir visualmente o preview e a impressão física na estação de produção. |
| **9. Regressão, views e manifest** | 68 arquivos PHP passaram no lint; JS passou em `node --check`; CSS: 575 regras, zero erros de parsing. `lang_keys_test`: 519 referências e paridade EN/PT/NL. Views e ações alteradas executadas com PDO simulado; testes anteriores e novos passaram. Chromium verificou 390/768/1280 px. Manifest/ZIP e instalação simulada sobre PL3 verificados. | Repetir a validação integrada após instalar em produção, especialmente migrações, backup, login e manutenção com sessões reais. |

## Testado aqui

- Base anexada conferida antes das alterações: `VERSION=1.1.0-pl3` e **163/163** checksums válidos.
- `admin_view_action_test.php`: **37/37** verificações de views e ações com PDO simulado.
- `admin_session_revocation_test.php`: **8/8** verificações de revogação e gate de manutenção.
- `admin_permissions_effective_test.php`: **4/4** cenários de permissões efetivas.
- `admin_migration_contract_test.php`: **16/16** verificações estáticas de migrações/schema/instalador.
- `admin_responsive_browser_test.py`: passou em Chromium para 390, 768 e 1280 px, incluindo diálogos, dependências da matriz, cartões e alturas dos botões.
- `admin_settings_cache_test.php` e `installer_view_smoke_test.php`: aprovados.
- Regressões anteriores: alpha2, alpha3, alpha4, alpha5, alpha6, final visual, PL2 views/visual, PL3 PDFs, traduções, dashboard, client IP, login throttle e sequência de versões: aprovadas.
- A instalação simulada foi feita sobre uma cópia limpa da base PL3 anexada; os **175/175** arquivos da árvore completa passaram em `CHECKSUMS.sha256`. O manifest declara **37 arquivos** e as duas migrações em `manifest.migrations`; o ZIP foi verificado contra todos os SHA-256. O pacote não inclui `config.php`, `storage/` nem `install.lock`.

## Pendente em produção

- Execução real das migrações 013/014 no MySQL e segunda execução para confirmar idempotência no banco real.
- Conferência das funções e permissões com os usuários existentes, seguida dos testes de manutenção com duas sessões reais.
- Backup, migrações e validação de login/HTTP 503 no servidor de produção.

**Limitação do ambiente de teste:** não há driver PDO de MySQL instalado. As views e ações foram executadas com PDO simulado; não foi aberta nem alterada uma base de produção.
