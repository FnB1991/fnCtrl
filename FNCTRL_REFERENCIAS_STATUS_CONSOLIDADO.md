# FNCTRL: status consolidado das referências (CRN/PO)

Data: 2026-11-23. Revisa `FNCTRL_PLANO_TECNICO_REFERENCIAS.md` (versão de 2026-11-22).

- O plano original **não foi alterado nem excluído**. Excluí-lo depende de autorização de Felipe (DL-022, item 4).
- Este documento diz o que já está decidido, o que segue aberto e onde está o conteúdo técnico do plano.
- Referências de decisão: `FNCTRL_DECISION_LOG.md` (DL-017 a DL-022) e `FNCTRL_ENGINEERING_DECISIONS.md`.

## 1. Estado geral

- Stage 1 (modelo CRN/PO, linhas PO-only): aprovada em DL-018.
- Stage 2 (regras de negócio, arquivamento, correção, impressão): encerrada tecnicamente no commit `d2c4d9a`, com HTTP 18/18 e MariaDB S1 a S14 OK (DL-022).
- Pendências abertas: seção 4.

## 2. Decisões D1 a D11

A recomendação padrão do plano é a coluna "padrão". Quando a decisão de Felipe diverge dela, o registro está indicado.

| ID | Tema | Estado | Registro |
|---|---|---|---|
| D1 | Edição x substituição | **Parcial.** Substituir ou remover referência emitida exige admin e justificativa de 10 caracteres ou mais. Preencher PO vazio, trocar PO-only por CRN e editar texto (P-15, P-16, P-25) não foram registrados. | DL-019 §5 e §6 |
| D2 | O que é "CMR emitido" | **Aberta.** Padrão: `Printed`. Não registrada. | — |
| D3 | Correção de embarque carregado | **Decidida.** Bloqueada para todos, inclusive admin, mesmo após reversão (invariante I1, `first_loaded_at`). | DL-021 a |
| D4 | Reversão, cancelamento após carga, despacho e "liberado" | **Parcial.** Cancelamento mantém CRN e PO reservados. Reversão só para admin, despacho e "liberado" não estão registrados. | DL-019 §4, DL-021 b |
| D5 | Onde o PO aparece | **Decidida, diferente do padrão.** O padrão do plano era PO só para Amazon; Felipe escolheu PO no CMR para qualquer cliente e, na etiqueta de palete, `CRN · PO` para não Amazon. O rótulo "Referência" ou "CRN" na tela de carga (P-13) segue aberto. | DL-019 §1, DL-020 §2 |
| D6 | Revisão do CMR e texto do evento | **Aberta.** | — |
| D7 | Consultas somente leitura em ambientes de produção | **Não registrada.** Nenhuma consulta de produção foi feita. | — |
| D8 | Uma instalação = um warehouse | **Decidida.** | DL-017 |
| D9 | Chave `shipments.reference_replace` | **Decidida na prática:** o papel `admin` autoriza, sem nova chave. | DL-019 §6 |
| D10 | Mudanças de infraestrutura para o arquivamento de 002 e backfill | **Aberta.** Relacionada ao atualizador, que segue congelado. | — |
| D11 | Número de migration e versão de destino | **Aberta** como decisão formal. Migrations em uso: 023, 024 e 025. Versão: seção "Unreleased" do changelog, sem número (DL-020 §5). | DL-020 §5 |

## 3. Pendências P-01 a P-28

**Resolvidas ou cobertas por decisão registrada:**
- P-02, P-03, P-06, P-08, P-09, P-10, P-11, P-12, P-14, P-17, P-20, P-23, P-26, P-28.
- P-17 pelo DL-017. P-26 pelo DL-021 a. P-06 pelo DL-019 §6. P-20 pelo DL-019 §4 e DL-021 b.
- P-02 pelo DL-019 §1 e DL-020 §2 (decisão de Felipe, diferente do padrão).
- P-08 e P-09 estão refletidos na migration 023 e nos commits de Stage 1 (`fa7eb1c`, linhas PO-only com `crn` NULL). Foram validados no MariaDB nas rodadas de Stage 2.
- Os demais itens acima seguem as classificações do plano original (RESOLVIDA ou sem decisão obrigatória).

**Abertas:**
- P-04, P-21: rastreabilidade de impressão (D6).
- P-05: migration 002 e linhas `active=0` em ambientes reais. Bloqueada por D7 e D10. Não verificada.
- P-07, P-27: reversão de carga e quem reverte (D4).
- P-13: rótulo da tela de carga para PO-only.
- P-15, P-16, P-25: edição x substituição (D1).
- P-18: backfill (CLI ou SQL). Não verificado nesta revisão.
- P-19: número de migration e versão (D11).
- P-22: autorização para consultas somente leitura (D7).
- P-24: definição de "CMR emitido" (D2).

## 4. Pendências abertas (operacionais e documentais)

1. **Validação física das etiquetas** com CRN e PO na mesma linha (DL-021 c, DL-022 item 2). Não está aprovada fisicamente. Se a leitura não for boa, a regra é voltar para duas linhas.
2. **Pendência de ambiente do `v161`** (OPcache no WSL), aceita por Felipe com evidência (DL-022 item 3, `FNCTRL_ENGINEERING_DECISIONS.md`, 2026-11-23). Não é regressão: a mesma falha ocorre em `8246bee`.
3. **Exclusão do plano original**, que depende de autorização de Felipe (DL-022 item 4).
4. **Decisões abertas:** D2, D4 (reversão e despacho), D6, D10, D11, P-13, e P-15, P-16, P-25 (D1).
5. **Verificações de produção** (D7, P-05, P-22): não feitas e não autorizadas.

## 5. Onde está o conteúdo técnico do plano original

| Seção do plano | Situação | Observação |
|---|---|---|
| §2 Regras de negócio | Parcialmente substituída | DL-019, DL-020 e DL-021 prevalecem onde divergem. |
| §3 Arquitetura e invariantes | Vigente | Modelo de linhas, PO-only e invariantes. |
| §4 Conflitos C1 a C7 | Parcialmente substituídos | C7 (ciclo de carregamento) foi substituído por I1 e DL-021. Os demais são referência para D1 a D6. |
| §6 Modelo de dados | Vigente | `shipment_refs`, `shipment_refs_archive` e a coluna `first_loaded_at` (migration 025). |
| §7 Integridade e concorrência | Vigente e implementada | `GET_LOCK`, `FOR UPDATE`, UNIQUE. Testes S3 e S14 no MariaDB. |
| §8 Plano de migração | Vigente, não executada | Depende de D7 e D10. Relevante para qualquer aplicação em ambiente real. |
| §9 Plano de implementação | Superada | A Stage 2 foi executada e encerrada. |
| §10 Testes e critérios | Vigente | 10.4 (MariaDB 11.8) foi executado no WSL. |
| §11 Riscos e limitações | Vigente | Principalmente R-18, R-19 e R-20. |
| §12 Decisões do PO | Consolidada na seção 2 deste documento | — |
| Revisão Técnica Independente (anexo) | Verificada contra o código (seção 7) | Restam decisões de produto e uma migração legada. Ver seção 7. |

## 6. Condições para excluir o plano original

- Felipe autoriza a exclusão.
- Nenhum item de §8, §11 e dos achados da revisão independente fica sem destino (seção 5 deste documento).
- As pendências da seção 4 continuam registradas aqui ou no `FNCTRL_DECISION_LOG.md`.

## 7. Verificação dos achados CRÍTICO e ALTO (RV-01 a RV-14)

Verificação feita em 2026-11-23 sobre o commit `66a3662`, em duas fontes: o código atual e o texto do próprio plano. Onde o plano descreve um desenho que a implementação não adotou, o achado é marcado como não aplicável ao código, sem ser dado como resolvido.

Legenda: **Resolvido** = corrigido e coberto por teste. **Mitigado** = risco reduzido, falta decisão ou dado. **Confirmado** = continua aberto. **Não se confirma** = o código não faz o que o plano afirma. **Não aplicável** = descreve desenho não adotado.

| Achado | Situação | Evidência no código | Pendência |
|---|---|---|---|
| RV-01 operador remove ou troca referência emitida | Resolvido | `save_shipment()` exige `role=admin` para remover ou substituir referência emitida (`shipments.php:220-223`), inclusive em POST direto. | Nenhuma. Teste: HTTP (operador recusado com `err_ref_change_admin`) e MariaDB S7/S8. |
| RV-02 migration 002 apaga dados sem transação | Confirmado (legado) | `002_shipment_refs.sql:18` executa `DELETE ... WHERE active=0`. O splitter recusa `START TRANSACTION`. Existe `migration_backup()` antes das pendentes (`migrations.php:13`, `system_updates.php:210`). | Não executar em legado sem dump verificado e Q1 a Q3. Decisão de Felipe. Sem teste: a migração não roda no sandbox. |
| RV-03 retenção de IP × `history` append-only | Confirmado (conflito) | `history_ip_cleanup()` faz `UPDATE history` (`helpers.php:292`). `schema.sql:82-83` cria triggers que bloqueiam `UPDATE` e `DELETE`. O erro é engolido pelo `try/catch`, então a retenção de 90 dias não roda em ambiente criado pelo schema. Não há decisão aprovada sobre retenção de IP nos registros. | Decisão de Felipe (D14): qual regra prevalece. Não alterar triggers sem essa decisão, pois `history` é trilha de auditoria. MariaDB: NOT EXECUTED (cliente `mariadb` ausente no sandbox). |
| RV-04 limites de coluna | Mitigado (PO) | CRN limitado a 40 caracteres (`shipments.php:84`), cabe em `ref_value VARCHAR(40)`. PO não tem limite no servidor e `po` é `VARCHAR(60)` (`schema.sql:39`). PO acima de 60 falha em modo estrito ou trunca. A concatenação `PO-`+`po_key` do plano não foi adotada: em linha só-PO, `crn` é NULL (migration 023). | Decisão de Felipe: tamanho máximo do PO. O DL-020 fixa "10 pt" como tamanho de fonte, não de caracteres. Teste de banco: NOT EXECUTED. |
| RV-05 contradições plano × schema | Não aplicável (código) | `po_key` é coluna gerada (`023:17-18`) e vale NULL sem PO, então não conflita com `UNIQUE`. Não há `CHECK` de consistência entre `po` e `ref_value`. | Verificar consistência com teste de banco. Não há teste nesta etapa. |
| RV-06 cancelamento de `Printed` por operador | Mitigado | `cancel_shipment()` não altera `shipment_refs`: a reserva continua (DL-021). O plano afirmava arquivamento, que o código não faz. Operador ainda pode cancelar embarque `Printed`. | Decisão de Felipe (D13): exigir admin para cancelar embarque emitido. |
| RV-07 sem recuperação para erro em embarque carregado | Confirmado (desenho) | I1 bloqueia correção (`new.php:4`). `revert_loaded()` não limpa `first_loaded_at` (migration 025). Após cancelamento, a reversão é recusada (`err_cancelled_pending`). | Decisão de Felipe (D12): caminho de retificação auditável. Pendente. |
| RV-08 cancelar carregado libera CRN | Não se confirma | `cancel_shipment()` não libera referências: o CRN continua reservado. | Risco residual de negócio: mercadoria que saiu sem registro. Decisão D13. |
| RV-09 backfill de `first_loaded_at` | Mitigado | Migration 025: sem evidência fica NULL (conservador). Cobre `loaded_at` atual e eventos `Loaded` e `Loading reverted`. | Inventário de `event_type` em dados legados (Q6) e marco de corte (D14). Dados reais: NOT EXECUTED. |
| RV-10 M4 como migration | Não aplicável (código) | A implementação não tem M4 como migration. | Corrigir o plano, se ele for mantido. |
| RV-11 `RELEASE_LOCK` antes do `COMMIT` | Resolvido | As quatro funções liberam o lock depois do `commit()` (`shipments.php:249, 289, 301, 313`). | Nenhuma. Teste: `tests/rv_review_regression_test.php` (RV-11). |
| RV-12 permissão por usuário sobrepõe o papel | Mitigado | `can()` consulta `user_permissions` antes de `role_permissions` (`auth.php:226-228`). A substituição de referência usa o papel (`shipments.php:223`), então uma concessão individual não a libera. A chave `shipments.reference_replace` não existe. | Decisão de Felipe (D15): bloquear concessão individual de `shipments.correct` e `shipments.cancel`, ou aceitar. |
| RV-13 nova chave na lista de escrita da licença | Resolvido (parte aplicável) | `FN_LICENSE_WRITE_PERMS` (`license.php:26`) inclui `shipments.correct`, `shipments.cancel` e `loading.confirm`. Permissões `loading.*` exigem o módulo `dock` (`license.php:173`), o que o plano não mencionava. | Regra de manutenção: toda chave de escrita nova entra na lista. |
| RV-14 impressão fiel ao valor armazenado | Mitigado | Corrigido: quando `iconv` falhava, o PDF recebia bytes UTF-8 crus. Agora vira `?` (`pdf.php`, commit `66a3662`). Teste: `tests/rv_review_regression_test.php`. Não corrigido: caractere fora de cp1252 no PO continua virando `?`, e não há regra de charset para CRN e PO. | Decisão de Felipe: aceitar apenas ASCII em CRN e PO, ou aceitar `?` na impressão. Teste de equivalência impressão × banco: NOT EXECUTED. |

Resumo: 3 resolvidos (RV-01, RV-11, RV-13), 6 mitigados ou confirmados com decisão pendente (RV-02, RV-03, RV-04, RV-06, RV-07, RV-12), 2 mitigados com pendência menor (RV-09 e RV-14), 1 não se confirma (RV-08) e 2 não aplicáveis ao código (RV-05, RV-10). Nenhuma correção nesta etapa mudou comportamento de produto. Os itens de decisão (D12 a D15, D14 para RV-03 e RV-09) aguardam Felipe.
