# fnControl PATCH v1.1.0-alpha1 — Dashboard + login hardening

- **Versão anterior:** 1.0.17
- **Nova versão:** 1.1.0-alpha1
- **requires:** 1.0.17
- **Migrações:** nenhuma
- **Exclusões:** nenhuma

## Alterações incluídas

### Etapa 1 — Dashboard
- Indicadores de envios criados e paletes criadas hoje, nesta semana e neste mês.
- Pendentes de carregamento, carregados hoje, parcialmente carregados e cancelados no mês.
- Lista de envios pendentes há mais de dois dias, com SH, cliente, dias pendentes e link para o detalhe.
- Top 5 clientes e transportadoras dos últimos 30 dias, com envios e paletes.
- Gráfico SVG responsivo dos últimos 14 dias: criados x carregados, sem biblioteca externa.
- Removido o atalho "+ New CMR" do cabeçalho do Dashboard; permanece na tela Envios.
- Envios recentes reutiliza o modo de cartões responsivo da lista Envios.

### Ajustes de segurança solicitados junto da Etapa 1
- Papel do usuário no menu lateral agora usa `t('role_'.$u['role'])` em EN/PT/NL.
- Texto `User rules` atualizado: 5 falhas do mesmo IP + login bloqueiam o par por 15 minutos; 20 falhas do mesmo IP bloqueiam o IP; as regras não bloqueiam a conta.
- Evento `Login blocked` é gravado no cruzamento do limite (5 por par / 20 por IP), e não em cada tentativa recusada durante o bloqueio; os 15 minutos são contados a partir da tentativa que atingiu o limite.
- Removido `usleep()`: o atraso progressivo de 1–5 segundos é calculado e informado ao usuário sem manter o processo PHP ocupado.

## 1. Testado aqui

- `php -l` em todos os arquivos PHP da base: aprovado.
- `node --check public/assets/app.js`: aprovado (JS não foi alterado).
- `php tests/login_throttle_unit_test.php`: aprovado; verifica a progressão 1–5 s, ausência de `usleep()`, início dos 15 minutos no cruzamento do limite e registro de histórico somente nesse cruzamento.
- `php tests/version_sequence_test.php`: aprovado; confirma com `version_compare()` que alpha1 > 1.0.17 e que as seis versões planejadas são estritamente crescentes.
- `sha256sum -c CHECKSUMS.sha256`: aprovado para todos os arquivos listados na árvore reconstruída.
- Manifest/ZIP: todos os arquivos declarados conferem com SHA-256; nenhum arquivo não declarado no ZIP; nenhum `config.php`, `storage/` ou `install.lock`.
- PHP disponível neste ambiente: ver relatório de lint; a validação foi feita no PHP disponível aqui, não em um servidor PHP 8.5 real.

**Limitação:** os testes unitários de login são sem banco e não simulam consultas MariaDB, sessão HTTP ou concorrência. O Dashboard foi validado por lint e inspeção das consultas; não foi executado contra os dados de produção.

## 2. Pendente em produção

### Aplicação
1. Faça backup normal do sistema e banco.
2. Envie `fnControl_patch_v1.1.0-alpha1.zip` pelo atualizador da versão 1.0.17.
3. Resultado esperado: o atualizador aceita `requires=1.0.17`, instala `1.1.0-alpha1`, não executa migrações e sai do modo manutenção.
4. Abra o Dashboard com um Admin, Operator e Viewer. Resultado esperado: cada papel aparece traduzido em EN/PT/NL; o Viewer só vê os indicadores permitidos pela permissão de Dashboard.

### Dashboard — telas e resoluções
5. Em 1280 px, confira os 10 indicadores: envios hoje/semana/mês; paletes hoje/semana/mês; pendentes; carregados hoje; parciais; cancelados no mês. Resultado esperado: números coerentes com os registros.
6. Em 768 px e 390 px, confira que os cards e rankings quebram em colunas sem rolagem horizontal da página.
7. Confira a lista de pendências >2 dias. Resultado esperado: somente CMR Printed + Loading Pending com `printed_at` anterior a 48 horas; cada SH abre seu detalhe.
8. Confira Top 5 clientes e Top 5 transportadoras. Resultado esperado: janela móvel de 30 dias, contagem de envios e soma de paletes por nome.
9. Confira o gráfico. Resultado esperado: 14 datas no fuso Europe/Amsterdam; envios são contados por `printed_at`, carregamentos por `loaded_at`.
10. Confira Envios recentes em 1280/768/390 px. Resultado esperado: tabela no desktop e cartões no celular, com rótulos e valores legíveis e sem rolagem lateral.
11. Confirme que "+ New CMR" não aparece no Dashboard e continua disponível em Envios para usuários com `shipments.create`.

### Login / Histórico
12. Gere 5 falhas do mesmo IP + login. Resultado esperado: um único evento `Login blocked` ao atingir o quinto erro; tentativas subsequentes bloqueadas não criam novos eventos.
13. Gere 20 falhas do mesmo IP usando logins distintos (sem atingir antes o limite de 5 para um par). Resultado esperado: um único evento do bloqueio por IP.
14. A partir de 30 falhas para o mesmo login, tente novamente. Resultado esperado: mensagem localizada "tente novamente em X s" com atraso progressivo até 5 s; a resposta não deve esperar/suspender o worker PHP.
15. Repita em EN/PT/NL. Resultado esperado: regras e mensagens traduzidas corretamente.
16. Confira o menu lateral. Resultado esperado: Admin/Operator/Viewer aparece como `Admin/Operator/Viewer`, `Administrador/Operador/Visualizador` e `Beheerder/Operator/Lezer`, conforme idioma.

### Critério de aprovação da Etapa 1
A Etapa 1 só deve ser considerada aprovada depois de conferir os resultados acima com dados reais e confirmar o Histórico e os layouts no navegador. Não há migração de banco nesta etapa.
