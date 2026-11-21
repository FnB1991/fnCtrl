# fnControl v1.3.0-pl11 — Código sem dados da empresa onde é usado

- **Version:** `1.3.0-pl11` · **Requires:** `1.3.0-pl10` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT.

## ANTES de instalar
1. Abra **Configurações** e clique em **Salvar**, sem mudar nada. Isso grava o remetente (empresa, rua, CEP/cidade, país).
2. Abra **Ajustes de página → CMR** e clique em **Salvar**, sem mudar nada. Isso grava o local de emissão (caixa 21).

Esta pl tira do código os valores padrão que eram usados quando esses campos nunca tinham sido salvos.

## Por quê
O código vai ser vendido para outros armazéns e não pode conter dados da operação onde nasceu. Os dados do banco (clientes, transportadoras, envios, histórico, configurações) **não mudam**.

## O que muda
- **Arquivos removidos** (via `delete` do manifesto; nenhum código usava):
  - `app/data/customers.csv` e `data/customers.csv`: lista antiga de 651 clientes, usada só pelo instalador da primeira versão;
  - `app/data/carriers.csv` e `data/carriers.csv`: transportadoras com nome e telefone de contato;
  - `docs/reference/Label_amazon.pdf`, `Label_normal.pdf`, `cmr_printed_aligned.jpg`: documentos reais de envios;
  - `docs/reference/PROMPT_PARA_O_CHATGPT.md`.
  - Fica `docs/reference/cmr_blank.jpg` (formulário CMR em branco).
- **Remetente sem valor padrão:** em `documents.php`, `new.php` e `settings.php`, `setting('sender_name'|'sender_postcode_city'|'sender_country', …)` agora tem padrão `''`.
- **Local de emissão sem valor padrão:** em `documents.php`, `new.php` e `page-setup.php`, `setting('place_city', …)` agora tem padrão `''`.
- **Aviso no Novo CMR:** enquanto o remetente estiver vazio, aparece "O remetente ainda não foi preenchido…", com link para Configurações para quem tem `admin.settings` (chave `sender_missing_hint` em en/pt/nl). Da mesma forma, enquanto `place_city` estiver vazio, aparece outro aviso, com link para Ajustes de página para quem tem `admin.page_setup` (chave `place_city_missing_hint`).
- **Textos:**
  - nome da empresa tirado do comentário da caixa 1 e cidade tirada do comentário da caixa 21 nos dois `cmr_field_positions_mm.csv` (as posições não mudam);
  - o envio de exemplo da página de teste de etiqueta usa cliente e CEP fictícios;
  - a árvore de pastas do `docs/SPEC.md` lista só `data/cmr_field_positions_mm.csv`;
  - fixture do teste de PDF com remetente fictício;
  - `docs/SPEC.md`, `PATCH_v1.2.2.md` e `PATCH_v1.2.6.md` sem nomes de empresa ou cliente.
- **Empacotamento:** o `build.py` agora preenche `delete` no manifesto com os arquivos que saíram.

## Correções da revisão (ChatGPT)
- **Cidade de emissão:** `place_city` ainda tinha a cidade da operação como padrão, e os dois CSVs a citavam no comentário da caixa 21. Agora o padrão é vazio, os comentários não citam a cidade e entrou o aviso `place_city_missing_hint`.
- **`docs/SPEC.md`:** a árvore de pastas ainda listava os CSVs removidos; agora lista só o que vai no pacote.

## Testes
- Novo `v130pl11_no_company_data_test.php`:
  - percorre todo o código (fora `storage/` e `vendor/`) procurando nomes e endereços da empresa e de clientes; a lista é codificada em rot13, para o teste não carregar os nomes;
  - confere que os arquivos removidos não existem;
  - confere que não há padrão de remetente;
  - confere o aviso e as traduções.
- `composer test`: lint 175/175, testes 107/107 (o teste do pl11 agora tem 18 checagens).
