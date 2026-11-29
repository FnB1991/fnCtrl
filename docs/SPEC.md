# SPEC — Sistema CMR / Labels / Shipments (PHP 8.3 + MariaDB)

> Documento único de regras do projeto. **Toda IA ou pessoa que trabalhar no código segue este arquivo e não muda o que está aqui** sem aprovação do Felipe.
> Se algo não estiver definido, pergunte antes de inventar.
> Versão 1.0 — 16-11-2026

---

## 0. Regras para quem desenvolve (leia primeiro)
1. Entregue **arquivos completos**, nunca trechos soltos, pseudocódigo ou "TODO".
2. Siga exatamente a **estrutura de pastas (§3)**, os **nomes de tabelas e colunas (§9)** e os **nomes de funções do núcleo (§10)**. Não renomeie nada.
3. Trabalhe **só no módulo/fase que recebeu**. Não altere arquivos do núcleo (`app/Core/*`) sem pedir.
4. PHP 8.3 com `declare(strict_types=1)`, sem erros nem warnings. PDO com prepared statements, CSRF em todo POST, saída escapada (`e()`), checagem de permissão no servidor.
5. Sem Composer, Node ou build. Bibliotecas de terceiros vão **dentro** de `app/Lib/` com a licença junto. FPDF **1.9** (`app/Lib/FPDF/`, arquivo original `fpdf.php` + `license.txt`) e PHP QR Code **1.1.4** (`app/Lib/QR/`, `qrlib.php` e dependências originais + `LICENSE`) são as versões incluídas nesta entrega.
6. Sem CDN externo: CSS, JS e fontes ficam locais em `public/assets/`.
7. Comentários no código em inglês. Textos de interface só via arquivos de idioma (§12).
8. No fim de cada entrega, liste: arquivos criados/alterados, migrações SQL novas, e como testar.

---

## 1. Visão do produto
Sistema web para armazém, que substitui uma planilha Excel de CMR. Três módulos que funcionam juntos ou separados conforme a licença:

| Módulo | Faz |
|---|---|
| **CMR** | Cria o envio e imprime o CMR na folha pré-impressa (Beurtvaartadres art. 3002, A4). Calibração de posições. Marca d'água. |
| **Labels** | Etiquetas de palete 152×102 mm com **QR Code por palete**. Modelos de etiqueta. |
| **Shipments** | Lista de envios, histórico, correção/cancelamento e a página **`/scan`** para o celular/tablet do operador marcar os paletes carregados lendo o QR. |

- Primeiro uso: um armazém na Holanda, com 1 admin e 1–2 operadores.
- Hospedagem de teste: CloudPanel, `https://cmr.fnsolutions.online`. Document root = `public/`. HTTPS chega por Cloudflare Tunnel (respeitar `X-Forwarded-Proto`). **Varnish desligado.**
- **eCMR (CMR digital)**: só no futuro. Não implementar agora, mas não fechar portas: os dados do envio ficam completos no banco.

---

## 2. Princípio central: o SH
**O Shipment Number (SH) é a chave de tudo.** Todo registro (referências, paletes, QR, leituras, impressões, correções, cancelamentos, histórico) pertence a um SH. Sem SH não existe envio.

### 2.1 SH automático (padrão)
- Gerado a partir do **1º CRN** do envio.
- Normalização do CRN: remover espaços, `-`, `_`, `.`, `/` e converter para maiúsculas. `26-10-NNR-370010` → `2610NNR370010`.
- Formato válido: `^(\d{2})(\d{2})NNR(\d+)$`, com mês entre 01 e 12.
- SH = `prefixo` (configuração, padrão `NL`) + `AA` + `MM` + dígitos depois de NNR.
  Exemplo: `2610NNR370010` → **`NL2610370010`**.
- Função já existente e obrigatória: `sh_from_crn()` em `app/Core/sh.php`.

### 2.2 SH manual (envios fora do padrão)
Quando o 1º CRN não segue o formato, ou não há referência nenhuma, o sistema **não bloqueia**: oferece "Criar SH manual".
- **Quem pode:** Operator e Admin (Viewer não).
- **Motivo obrigatório**, de 5 a 200 caracteres (ex.: "envio de amostra", "retorno ao fornecedor").
- Duas opções:
  1. **Sequencial do sistema:** `prefixo + AAMM + "M" + contador de 4 dígitos do mês`. Exemplo: `NL2611M0001`. O contador vem da tabela `sh_counters` e é gerado dentro de uma transação com `SELECT … FOR UPDATE`.
  2. **Digitado:** 3–20 caracteres `[A-Z0-9-]`, convertido para maiúsculas. **Não pode** ter o formato de um SH automático (`^prefixo\d{5,}$`), para nunca colidir com um SH futuro gerado por CRN. Não pode já existir.
- O envio fica com `sh_mode = 'manual'`, e o motivo vai para `shipments.manual_reason` e para o histórico (evento `SH Manual Created`).
- Na interface, o SH manual aparece com o selo "Manual".

### 2.3 Referências
- Um envio tem de **0 a 10 referências** (0 só é permitido com SH manual).
- Cada referência é classificada automaticamente:
  - `crn`: segue o formato NNR. É salva normalizada e é **única no sistema para sempre**: um CRN já usado em outro SH (ativo ou cancelado) é bloqueado com a mensagem "This CRN belongs to SH X".
  - `other`: qualquer outro texto (PO interno, pedido, código livre), até 40 caracteres. Não é única e é salva como digitada (trim).
- **Amazon**: cliente cujo nome contém `amazon`, `amzn` ou `amz` (sem diferenciar maiúsculas). O campo PO aparece e é **obrigatório para cada referência**. Em não-Amazon o PO fica oculto e vazio.
- A verificação de duplicidade roda em transação com bloqueio de linha **e** é garantida por índice único no banco (§9).

### 2.4 Peso
- **Só o peso bruto (gross).** O peso líquido foi **removido**: o Excel calculava `bruto × 0,8`, o que não é válido.
- O CMR exige apenas o peso bruto (caixa 11).
- Campo opcional `net_kg_manual`: nunca é calculado e só é impresso se for preenchido. Fica oculto por padrão (configuração `show_net_weight_field = 0`).

---

## 3. Estrutura de pastas

> **Nota (atualizada 2026-11-28, auditoria de limpeza do repositório):** a árvore abaixo descrevia o plano
> original do projeto (`app/Core/`, `app/Modules/{Cmr,Labels,Shipments}/`, `app/Pages/`, uma PWA separada em
> `public/scan/`). O código implementado seguiu uma estrutura mais simples e **achatada**, sem essas subpastas por
> módulo — provavelmente uma decisão tomada durante a Fase 1/2 e nunca refletida de volta aqui. A árvore abaixo
> reflete a estrutura real em v2.1.1. §4 e §13 deste documento ainda não passaram por essa mesma correção (ver os
> avisos de desatualização já existentes nessas seções).

```
/                      (raiz do site no CloudPanel)
├─ public/             ← única pasta pública (Root Directory = <site>/public)
│  ├─ index.php        ← front controller único (?p=pagina); todas as rotas, inclusive /scan (route
│  │                      "loading-scan"), passam por aqui — não existe uma PWA separada nem service worker
│  ├─ login.php, logout.php, privacy.php, image.php ← entry points fora do front controller
│  └─ assets/ (app.css, app.js e demais .js por tela, fonts/, img/, vendor/ com jsQR)
├─ app/
│  ├─ core/            ← bootstrap, db, auth, totp, csrf/helpers, history (app/core/helpers.php), sh
│  │                      (shipments.php), license(_online).php, render.php (i18n/layout), migrations, reports,
│  │                      documents (geração de CMR/etiquetas em PDF), scanning, customer_quality/_verification
│  ├─ views/            ← uma view por rota (ex.: new.php, shipments.php, loading.php, loading-scan.php,
│  │                      customers.php, settings.php, reports.php, changelog.php), sem subpastas por módulo;
│  │                      inclui partials/ para trechos reaproveitados entre views
│  ├─ data/            ← changelog.php ("What's new" multilíngue) e cmr_field_positions_mm.csv (config viva,
│  │                      distinto do CSV histórico abaixo — ver nota em §16)
│  └─ Lib/             ← FPDF, gerador de QR (com as licenças originais dentro de cada pasta)
├─ lang/ (en.php, pt.php, nl.php)
├─ sql/ (schema.sql + migrations/NNN_nome.sql)
├─ data/ (cmr_field_positions_mm.csv)
├─ storage/ (uploads, secrets, updates, verification, migrations) — gravável, bloqueado da web
├─ bin/ (scripts de linha de comando: build/assinatura de update, instalador, housekeeping, etc.)
├─ tests/ (suíte PHP própria + testes Python/Playwright)
└─ config.php          ← gerado pelo instalador, FORA de public/
```

---

## 4. Usuários e permissões
| Ação | Admin | Operator | Viewer |
|---|---|---|---|
| Ver envios e histórico do SH | ✓ | ✓ | ✓ |
| Criar envio / imprimir CMR e etiquetas / reimprimir | ✓ | ✓ | — |
| Criar SH manual (motivo obrigatório) | ✓ | ✓ | — |
| Corrigir envio (antes de Loaded) | ✓ | ✓ | — |
| Cancelar envio Pending (motivo) | ✓ | ✓ | — |
| Cancelar envio Loaded / reverter Loaded (motivo) | ✓ | — | — |
| Escanear paletes (`/scan`) | ✓ | ✓ | — |
| Clientes e transportadoras (CRUD) | ✓ | ✓ | — |
| Usuários, configurações, aparência, modelos, licença, histórico geral | ✓ | — | — |

- Senha: `password_hash`, mínimo 10 caracteres com letras e números. Bloqueio de 15 min após 5 erros. Reset pelo Admin gera senha temporária com troca obrigatória.
- **PIN de 4–6 dígitos opcional** por usuário, só para entrar no `/scan`. O PIN só vale num aparelho que já fez login completo uma vez (cookie de aparelho confiável, 30 dias).
- Fuso horário: `Europe/Amsterdam`.

---

## 5. Status do envio
- `cmr_status`: `Printed` | `Cancelled`
- `loading_status`: `Pending` | `Partial` | `Loaded`
- **Correção/reimpressão:** mesmo SH, `rev + 1`, evento no histórico com "campo: antes → depois". A revisão **nunca** aparece no CMR impresso. Correção é bloqueada se `loading_status = Loaded`.
- **Cancelamento:** o SH cancelado fica reservado para sempre e não pode ser reativado. Os CRNs dele continuam reservados.
- Lista de reimpressão: últimos 90 dias (configurável).

---

## 6. Paletes e QR Code
- Ao salvar um envio com N paletes, são criadas N linhas em `pallets` (`pallet_no` de 1 a N).
- Código do palete: `{SH}-P{nn}`, com 2 dígitos (3 se N > 99). Exemplo: `NL2610370010-P01`.
- **Conteúdo do QR:** `{código}.{token}`, onde `token` = 6 primeiros caracteres base32 de `HMAC-SHA256(app_secret, código)`. Exemplo: `NL2610370010-P01.K7Q2MX`.
  - O QR **não contém** nome nem endereço de cliente.
  - O token impede QR falsificado ou digitado errado.
  - Leitura manual: o operador pode digitar só o código (sem token), com evento `Manual Entry` no histórico.
- Se uma correção mudar o número de paletes (só antes de Loaded): paletes a mais são criados e os que sobram são marcados `void`. Os QRs antigos de paletes `void` passam a dar erro na leitura.

---

## 7. Página `/scan` (celular / tablet)
Objetivo nº 1: **garantir que o palete certo entre no caminhão certo.** A sequência não importa, mas fica registrada.

**Fluxo**
1. Login (ou PIN em aparelho confiável). A tela é otimizada para celular e, no tablet, mostra a lista ao lado da câmera.
2. Escolher o envio: escanear qualquer palete do envio, ou buscar por SH, cliente ou transportadora entre os envios `Pending`/`Partial`.
3. Tela de leitura: cabeçalho com SH, cliente, país e transportadora; câmera com mira; contador `x / N` com barra de progresso; lista dos paletes.
4. Resultado de cada leitura:
   - **OK** (palete deste envio, ainda não lido): verde, vibração curta. Grava `scanned_at`, `scanned_by` e `scan_seq` (ordem 1, 2, 3…).
   - **Já lido**: aviso cinza "Already scanned at hh:mm". Nada é gravado de novo.
   - **Palete de outro envio**: **tela vermelha cheia "NÃO CARREGAR / DO NOT LOAD"**, som de alerta e vibração longa. Mostra o SH, cliente e transportadora de onde ele é. O operador precisa tocar "Entendi". Evento `Wrong Pallet Scanned` no histórico.
   - **Inválido / cancelado / void**: tela vermelha com o motivo. Evento no histórico.
5. Quando todos os paletes forem lidos, o envio vira `Loaded` (`loaded_source = 'scan'`) e abre a tela de conclusão, com placa do caminhão, lacre e foto (todos opcionais, configurável se obrigatórios). A sequência é salva no histórico: "P02 → P01 → P04 …".
6. "Marcar como carregado sem ler todos": Operator ou Admin, com motivo obrigatório. Grava `loaded_source = 'manual'` e evento `Loaded Without Full Scan`.

**Técnico**
- Câmera: `html5-qrcode`, servido localmente. Também aceita **leitor físico** (Zebra/Honeywell em modo teclado): um campo de foco permanente recebe o código + Enter.
- PWA: `manifest.webmanifest` + `sw.js`. Pode ser instalado na tela inicial.
- **Offline:** as leituras vão para uma fila no IndexedDB, com `client_event_id` UUID, e sincronizam ao reconectar. O servidor ignora duplicados pelo UUID. A validação de palete errado acontece no aparelho com a lista de paletes baixada; se estiver offline e o código não for conhecido, aparece aviso amarelo "não verificado".
- API JSON em `public/index.php?p=api/scan` (POST com CSRF/token de sessão). Resposta `{status: ok|already|wrong_shipment|invalid|void|cancelled, …}`.
- Botões com no mínimo 48 px. Texto grande. Funciona com luvas.

---

## 8. Telas (desktop)
1. **Dashboard**: contadores (Pending, Partial, carregados hoje, CMRs de hoje, cancelados) e últimos envios.
2. **Novo envio** (formulário com prévia ao vivo):
   - Busca de cliente com autocomplete. Dados editáveis só para este envio. Opção de salvar como novo cliente.
   - 10 linhas de referência (+ PO se Amazon). O SH é calculado ao vivo. Se a referência estiver fora do padrão, aparece o botão "Criar SH manual" (§2.2).
   - Paletes (1–99), CTN, peso bruto (kg), mercadoria (padrão "Computer parts"), transportadora planejada, até 3 linhas de instrução (caixa 13), data do CMR (padrão hoje).
   - Botões: **Salvar + CMR**, **Salvar + Etiquetas**, **Salvar + os dois** (os botões aparecem conforme os módulos ativos).
3. **Envios**: tabela com busca e filtros (SH, cliente, referência, PO, transportadora, data, status, manual/auto). Ações por linha: ver, reimprimir CMR, reimprimir etiquetas, corrigir, cancelar, ver leituras, histórico do SH.
4. **Detalhe do SH**: dados, paletes com status de leitura, linha do tempo do histórico.
5. **Clientes / Transportadoras**: CRUD, busca, importar/exportar CSV.
6. **Usuários** (Admin).
7. **Configurações** (Admin), em abas: Empresa, CMR (calibração), Etiquetas, Aparência, Scan, Licença.
8. **Histórico** (Admin): filtro por SH, usuário, tipo e data.

---

## 9. Banco de dados (nomes fixos)
Charset `utf8mb4`, InnoDB. As tabelas `users`, `customers`, `carriers`, `shipments`, `shipment_refs` e `history` já existem no passo 1 (`sql/schema.sql`). Alterações vêm por migração.

- **shipments**: o que já existe, mais `sh_mode ENUM('auto','manual') NOT NULL DEFAULT 'auto'`, `manual_reason VARCHAR(200) NULL`, `cmr_date DATE`, `net_kg_manual DECIMAL(10,2) NULL` (substitui `net_kg`), `seal_no VARCHAR(40) NULL`, `load_photo VARCHAR(200) NULL`. `loading_status` passa a `ENUM('Pending','Partial','Loaded')`.
- **shipment_refs**: `id, sh, position (1–10), ref_type ENUM('crn','other'), ref_value VARCHAR(40), po VARCHAR(40)`.
  - Unicidade de CRN: coluna gerada `crn_unique VARCHAR(40) AS (IF(ref_type='crn', ref_value, NULL)) STORED` + `UNIQUE KEY uq_crn (crn_unique)`. NULLs não colidem.
  - `UNIQUE (sh, position)`.
- **pallets**: `id, sh, pallet_no, code VARCHAR(30) UNIQUE, status ENUM('active','void'), scanned_at DATETIME NULL, scanned_by VARCHAR(64) NULL, scan_seq INT NULL, scan_source ENUM('camera','keyboard','manual') NULL`. `UNIQUE (sh, pallet_no)`.
- **scan_events**: `id, client_event_id CHAR(36) UNIQUE, ts, user_login, device_id, raw_code, result, sh_expected, sh_found, pallet_code`. Guarda todas as leituras, incluindo as erradas.
- **sh_counters**: `period CHAR(4) PK (AAMM), last_no INT`.
- **settings**: `k VARCHAR(80) PK, v TEXT`.
- **label_templates**: `id, name, is_default, width_mm, height_mm, elements JSON` (Fase 5).
- **cmr_fields**: `field_key PK, x_mm, y_mm, w_mm, h_mm, font, size_pt, align, visible`. Valores iniciais carregados de `data/cmr_field_positions_mm.csv`.
- **history**: append-only com os triggers que já existem. Novos `event_type`: `SH Manual Created`, `Pallet Scanned`, `Wrong Pallet Scanned`, `Manual Entry`, `Shipment Partial`, `Shipment Loaded`, `Loaded Without Full Scan`, `Loading Reverted`, `Pallets Changed`.

---

## 10. Núcleo (funções fixas em `app/Core`)
`db(): PDO` · `e(string): string` · `t(string $key, array $vars=[]): string` · `csrf_field()` / `csrf_check()` · `current_user(): ?array` · `require_role(string ...$roles)` · `setting(string $k, $default=null)` · `history_add(string $type, ?string $sh, ?string $prev, ?string $new, ?string $details=null): string` (devolve o event_id) · `norm_crn()` · `sh_from_crn()` · `sh_manual_next(): string` · `is_amazon_name()` · `module_enabled(string $m): bool` · `pallet_token(string $code): string`.

---

## 11. PDFs
### 11.1 CMR
- A4 retrato, sem margens, **só os textos** (a folha já vem impressa). Helvetica.
- Posições de `cmr_fields`. x/y = canto superior esquerdo em mm. Texto longo reduz a fonte até caber.
- Calibração padrão (já medida na impressora do armazém): `x_final = x × 1.000 + offset_x`, `y_final = 5 + (y − 5) × 1.020 + offset_y`, offsets = 0. Editável por impressora em Configurações.
- Conteúdo: remetente (caixas 1 e 22), destinatário (2), local de entrega (3), local e data de carregamento (4), "See details in attached Packing List" (5), resumo ("This Order Contains: N Pallet(s)", "Quantity: N CTN", "Gross Weight N Kgs"), referências em 2 colunas de 5 (+ PO se Amazon), **peso bruto na caixa 11**, mercadoria (9), "Keep dry!" + instruções (13), transportadora (16), cidade + data (21), "Name:/TruckNr.:/Date:" (23), SH só com os dígitos ao lado do "NL" pré-impresso (para SH manual, imprimir o SH inteiro sem o prefixo).
- **Remover** a linha "Net Weight" e os campos `g_l4`/`g_v4` do CSV. Imprimir "Net Weight" só se `net_kg_manual` estiver preenchido.
- Marca d'água: só em PDFs de cópia/arquivo, nunca na folha pré-impressa (a menos que esteja configurado).
- Página de calibração com réguas de 150 mm e 250 mm.
- Instrução na tela: imprimir em **Actual size / 100%**.

### 11.2 Etiquetas
- 152 × 102 mm paisagem, uma página por palete (1/N … N/N), para a Zebra ZP 450.
- Layout aprovado: logo + empresa + endereço; SH à direita; SHIP TO com nome grande (reduz até caber) + cidade, país + caixa com o ISO do país; PALLET "1 / N"; referências (até 5 grandes, 6–10 em 2 colunas) ou PO se Amazon; linha inferior CARRIER · CTN - TOTAL SHIPMENT · WEIGHT / PALLET (AVG) (`≈ bruto ÷ paletes`, sem ≈ se for 1 palete) · DATE dd-mm-yyyy; rodapé "Computer parts · Keep dry!" ou "AMAZON ORDER · apply the Amazon pallet label as well".
- **Novo: QR Code** de cada palete (§6), cerca de 22 × 22 mm, no canto inferior direito, com o código legível embaixo. Nenhum texto pode ser cortado.
- O CMR e as etiquetas saem sempre em **inglês**.

---

## 12. Idiomas e aparência
- Interface em **en / pt / nl** (`lang/*.php`), preferência por usuário.
- Aparência (Admin): 5 paletas (Violeta `#6d28d9`, Oceano `#1d4ed8`, Floresta `#047857`, Brasa `#c2410c`, Grafite `#334155`), claro/escuro por usuário, logo do sistema, logo das etiquetas, marca d'água (texto ou logo, opacidade 4–30%).
- Fontes locais: Inter (texto), Space Grotesk (títulos), JetBrains Mono (números/códigos). Ícones SVG inline.
- Referência visual: canvas de design "CMR – direções de design" (telas A–G).

---

## 13. Módulos e licença (Fase 6)
- `settings.license_key` = JSON assinado (Ed25519, chave pública embutida) com `customer`, `modules: ["cmr","labels","shipments"]`, `expires`, `domain`.
- `module_enabled()` lê a licença. Sem licença válida = modo teste com todos os módulos e uma faixa "TRIAL".
- Menus, rotas e botões respeitam os módulos ativos. Combinações válidas: qualquer uma. Só Labels = digitar dados direto na etiqueta; Shipments sem CMR/Labels = envios importados por CSV.

---

## 14. Fases e critérios de aceite
| Fase | Escopo | Pronto quando |
|---|---|---|
| **1** | Instalador web (idioma, checagens, banco, carga dos CSVs, 1º Admin, empresa, `install.lock`), núcleo, login, usuários, clientes, transportadoras, **Novo envio** (SH auto + manual), **Envios**, **etiquetas com QR em PDF** | Instala do zero pelo navegador. SH automático e manual funcionam. CRN duplicado é bloqueado. Amazon exige PO. Etiquetas 1/N…N/N com QR legível pelo celular. |
| **2** | `/scan` (PWA, câmera, leitor físico, offline, alertas), Partial/Loaded, detalhe do SH com leituras | Palete de outro envio dá tela vermelha. Todos lidos = Loaded. Sequência no histórico. Funciona sem rede e sincroniza. |
| **3** | CMR PDF + calibração por impressora + página de calibração | O CMR impresso na folha real fica alinhado igual ao Excel. |
| **4** | Aparência (paletas, claro/escuro, logos, marca d'água) | As configurações valem para todos os usuários. A marca d'água aparece só onde configurado. |
| **5** | Editor visual de etiquetas + editor de posições do CMR (arrastar, mm, salvar modelos) | Mover um campo no editor muda o PDF. "Restaurar padrão" funciona. |
| **6** | Licença por módulos | Desligar um módulo esconde menus e bloqueia as rotas dele. |
| Futuro | eCMR via plataforma certificada eFTI | — |

Cada fase vai como um `.zip` com **só os arquivos novos/alterados** + migração SQL + `CHANGELOG.md` + passos de teste.

---

## 15. Divisão sugerida entre IAs
- **Claude:** núcleo + Fase 1 (base) e Fase 3 (CMR calibrado).
- **Outra IA (ex.: ChatGPT):** traduções completas `lang/*.php`, Fase 4 (aparência), revisão de código contra este SPEC.
- **Outra IA / conta:** Fase 2 (`/scan`) **depois** da Fase 1 pronta e testada.
- Nunca duas IAs no mesmo arquivo ao mesmo tempo. Sempre a partir da última versão do repositório Git.
- Antes de juntar uma entrega: peça a outra IA "verifique se este código segue o SPEC.md".

## 16. Anexos que acompanham este SPEC
`app/data/cmr_field_positions_mm.csv` (posições calibradas) e `docs/reference/cmr_blank.jpg` (formulário CMR em branco). Dados de clientes, transportadoras e documentos reais de operação não acompanham o código (v1.3.0-pl11).

### Revisão pós-teste (16-11-2026)
- Correção de shipment substitui as referências antigas do SH na transação e registra as referências anteriores no histórico.
- Migração 002 descarta referências inativas após o backup pré-migração e antes de criar as chaves únicas.
- SH manual é estável durante correções; números sequenciais só são alocados após validação do formulário.
- `app_secret` fica persistido em `settings` e não é rotacionado automaticamente.
- Referências não-CRN são impressas pelo valor de exibição original.
- Reimpressão de documentos é restrita a admin/operator.

### v1.9.0 — FNCTRL Analytics e evolução do Dashboard (27-11-2026, em `feature/v1.9.0-evolution`, aguardando aprovação)
Nota: a tabela de permissões em §4 e a lista de módulos em §13 refletem o desenho original do produto e já
estavam desatualizadas antes desta revisão (não incluem, por exemplo, `dock`/`verification`/`loading.*`,
adicionados em fases anteriores); esta nota documenta apenas o que foi adicionado agora, sem reescrever
aquelas seções.
- **Novo módulo licenciado `analytics`** (além de `cmr`/`labels`/`shipments` em §13 e `dock`/`verification`
  de fases anteriores): relatórios operacionais (`/reports`) com volume de envios/paletes, agrupamento por
  cliente e transportadora, status operacional e comparação entre períodos, com filtros salvos por usuário
  e exportação CSV. Sem a licença `analytics`, o módulo fica totalmente inacessível — a verificação ocorre
  no backend (`license_perm_allowed()`), antes de qualquer checagem de permissão, e nenhuma permissão
  individual pode contornar a ausência da licença.
- **Novas permissões**: `reports.view`, `reports.export` (export depende de view). Negadas por padrão para
  Operator e Viewer; apenas Admin tem acesso completo, e somente com a licença ativa.
- **Dashboard**: painel opcional de comparação entre períodos, visível apenas com `reports.view`, reutilizando
  a mesma camada de agregação do Analytics (`app/core/reports.php`) em vez de duplicar consultas. Os KPIs
  fixos, seus links e os rankings existentes continuam exatamente como antes para quem não tem a licença.
- **History**: paginação (50/página) substitui o corte silencioso em 1000 registros; filtros e ordenação
  preservados.
- **Shipments**: aviso visível quando a lista de reimpressão está usando a janela padrão de busca
  (`reprint_search_days`, lido dinamicamente), em vez de um limite de 90 dias fixo e implícito.
- Migrações novas: `024_saved_filters.sql`, `025_shipments_analytics_indexes.sql`, `026_reports_permissions.sql`
  — nenhuma executada fora de desenvolvimento/staging até a aprovação.
- Fontes WOFF2 oficiais (Inter, Space Grotesk e JetBrains Mono) ainda não estão incluídas; não substituir por arquivos de fonte de outra família.
