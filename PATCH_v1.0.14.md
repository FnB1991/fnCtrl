# fnControl v1.0.14 — Patch notes

**Base:** 1.0.13  
**Nova versão:** 1.0.14  
**Requires:** 1.0.13  
**Migrações:** nenhuma (`migrations: []`)  
**Exclusões:** nenhuma (`delete: []`)

## Arquivos no patch
- `CHANGELOG.md` — Registro das mudanças.
- `CHECKSUMS.sha256` — Hashes da versão completa (94 arquivos de app/, public/ e lang/), atualizados a partir da base v1.0.13.
- `PATCH_v1.0.14.md` — Este relatório.
- `VERSION` — Atualizado para 1.0.14.
- `app/views/users.php` — Regras server-side de edição de permissões, papel Admin e contas Admin; aviso e confirmação na grade.
- `lang/en.php` — Novas mensagens de segurança em inglês.
- `lang/nl.php` — Novas mensagens de segurança em holandês.
- `lang/pt.php` — Novas mensagens de segurança em português.

## Segurança implementada
1. A ação `permissions` rejeita no servidor qualquer tentativa de alterar as permissões do próprio usuário logado.
2. Somente usuário cujo papel real é `admin` pode alterar `admin.*`, atribuir o papel `admin` ou administrar contas Admin (incluindo ativar/desativar e redefinir senha). Ter apenas `admin.users` não é suficiente.
3. A grade exibe aviso sobre acesso administrativo; marcar uma permissão `admin.*` por um Admin exige confirmação. Para operadores não-Admin, caixas `admin.*` ficam somente leitura e o servidor preserva seus valores mesmo se um POST manipulado tentar alterá-los.

## Verificações executadas
- `php -l` em todos os 48 arquivos PHP da árvore completa: aprovados.
- `node --check public/assets/app.js`: não aplicável a mudanças; arquivo não foi alterado.
- Formulários POST nas telas da aplicação: conferidos com `csrf_field()`; a tela `users.php` mantém CSRF nos formulários de criação, papel, status, redefinição e permissões.
- SHA-256 dos arquivos declarados no manifest conferido com `sha256sum`.
- `node --check public/assets/app.js`: aprovado (arquivo inalterado).
- Estrutura do ZIP conferida; arquivos diretamente na raiz; `delete: []`, `migrations: []`, `requires: 1.0.13`.

## Testes funcionais recomendados em homologação
1. Usuário não-Admin com `admin.users` tenta POST `action=permissions` para seu próprio ID: deve ser recusado.
2. Usuário não-Admin com `admin.users` tenta conceder/revogar qualquer `admin.*`: deve ser recusado e os valores existentes preservados.
3. Usuário não-Admin tenta atribuir `role=admin` ao criar ou editar usuário: deve ser recusado.
4. Usuário não-Admin tenta editar, ativar/desativar ou redefinir senha de conta Admin: deve ser recusado.
5. Admin marca uma permissão `admin.*`: deve aparecer aviso e confirmação antes de permitir.
6. Admin não perde a capacidade de administrar usuários e permissões; sua própria grade de permissões permanece indisponível.

**PENDENTE — validação externa:** executar os cenários com usuários reais/sessões reais no PHP 8.5.12 e MariaDB de homologação.
