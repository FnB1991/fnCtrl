# PATCH v1.0.12

- Versão anterior: `1.0.11`
- Nova versão: `1.0.12`
- `manifest.json`: `requires: 1.0.11`; `delete: []`; `migrations: []`.
- Migrações SQL: nenhuma. Não é necessário clicar em Atualizar banco.
- ZIP com caminhos relativos diretamente na raiz; sem pasta externa.

## Arquivos incluídos

- `CHANGELOG.md`
- `CHECKSUMS.sha256`
- `VERSION`
- `app/core/documents.php`
- `app/core/helpers.php`
- `app/core/render.php`
- `app/core/system_updates.php`
- `app/views/carriers.php`
- `app/views/customers.php`
- `app/views/dashboard.php`
- `app/views/detail.php`
- `app/views/history.php`
- `app/views/integrity.php`
- `app/views/label-test.php`
- `app/views/loading.php`
- `app/views/new.php`
- `app/views/password.php`
- `app/views/shipments.php`
- `app/views/system-update.php`
- `app/views/update-database.php`
- `lang/en.php`
- `lang/nl.php`
- `lang/pt.php`
- `public/assets/app.css`
- `public/assets/app.js`
- `public/image.php`
- `public/index.php`
- `manifest.json` e `PATCH_v1.0.12.md` (raiz)

## Alterações

### A. Atualizador / Integridade
- `update_manifest()` normaliza `delete` e `migrations` ausentes para arrays vazios e rejeita tipos inválidos.
- Backup e staging recebem sufixo aleatório.
- Falha de migração fica registrada como `migration_failed`, mantendo backup e modo manutenção.
- Reversão aceita a atualização mais recente com status `applied` ou `migration_failed`; restaura arquivos e VERSION, sem reverter SQL.
- Ação Admin para sair do modo manutenção com reconfirmação de senha.
- ZIPs de incoming removidos após recusa/aplicação; limpeza de arquivos com mais de 24 horas e backups com mais de 90 dias.
- Aviso para reverter pacote `-test` antes de outro patch.
- Integridade ignora `app/Lib/QR/cache/*` e `public/install/install.lock`; `update_dirs()` é chamado antes das permissões e os estados inexistente/sem permissão são distintos.
- Requisito mínimo PHP 8.3.

### B. Transportadora
- Transportadora planejada permanece opcional na criação e impressão.
- Sem transportadora, CARRIER na etiqueta recebe linha em branco; caixa 16 do CMR permanece vazia.
- Transportadora real obrigatória no carregamento, com pré-preenchimento da planejada.
- A tela Teste de etiqueta oferece geração de amostra com DSV e sem transportadora (`carrier=none`).
- Painel e Detalhe mostram “A definir” quando vazia.

### C. Operação
- Confirmação modal antes de carregar/cancelar, mostrando SH, cliente, paletes e motivo; botão principal usa o texto da ação.
- Envios e Carregamento usam cartões em telas abaixo de 900 px; Clientes e Transportadoras mostram visão compacta.
- Menu inferior Mais inclui Clientes, Transportadoras e páginas Admin.
- Histórico de impressão é gravado somente pelo botão Imprimir e deduplicado por usuário, SH e evento em 10 minutos.
- Painel exibe quatro KPIs e pendências por transportadora.

### D. Textos e detalhes
- Atualizados textos de senha, banco, teste de etiqueta, loaded_by e detalhes de CMR criado em EN/PT/NL.
- Rota inexistente usa a página 404 traduzida.
- Botões de estado mostram Desativar/Reativar conforme estado.
- Botão × fica oculto quando existe apenas uma referência.
- Idiomas em maiúsculas, 13 px, ativo em negrito.
- Removidos cabeçalhos PHP duplicados X-Content-Type-Options e Referrer-Policy (não havia emissões PHP restantes nos arquivos verificados; Nginx permanece responsável).

## Testes executados neste ambiente

- PHP CLI disponível: `8.4.24` (requisito do produto: PHP >= 8.3; servidor informado: 8.5.12).
- `php -l`: **47/47 arquivos PHP aprovados**.
- `csrf_field()` em formulários POST estáticos: **27/27 formulários aprovados**, nenhum sem CSRF.
- `node --check public/assets/app.js`: aprovado.
- SHA-256 dos arquivos do manifest e do CHECKSUMS.sha256: conferidos com `sha256sum` após empacotamento.
- Estrutura ZIP: arquivos na raiz, manifest na raiz, sem pasta externa; sem `config.php`, `storage/`, `install.lock`, caminhos absolutos, `..` ou links simbólicos.

## PENDENTE — validação externa

1. Validar o próprio ZIP chamando `update_manifest()` / `update_validate()` do fnControl em PHP com `ZipArchive` habilitado.
2. Gerar e inspecionar/leitura dos QR codes das etiquetas de teste com e sem transportadora em PHP com GD habilitado.

Esses dois itens não foram executados neste ambiente e não estão marcados como aprovados. Também não foi executado teste real de aplicação/rollback em banco/servidor nesta sessão.

## Instalação

1. Faça backup do banco e dos arquivos.
2. No Admin, abra `?p=system-update` e envie `fnControl_patch_v1.0.12.zip`.
3. Revise o plano, confirme com a senha e marque o aceite.
4. Após aplicar, abra `?p=integrity` e confira o resultado.

Nenhum arquivo precisa ser apagado manualmente.
