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
| Revisão Técnica Independente (anexo) | **Não reconciliada** com a implementação | Os achados CRÍTICO e ALTO precisam ser conferidos contra o código antes de excluir o plano. |

## 6. Condições para excluir o plano original

- Felipe autoriza a exclusão.
- Nenhum item de §8, §11 e dos achados da revisão independente fica sem destino (seção 5 deste documento).
- As pendências da seção 4 continuam registradas aqui ou no `FNCTRL_DECISION_LOG.md`.
