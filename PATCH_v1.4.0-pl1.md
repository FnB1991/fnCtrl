# fnControl v1.4.0-pl1 — Instalador para cliente novo, assistente de primeiro acesso e modo demonstração

- **Version:** `1.4.0-pl1` · **Requires:** `1.3.0-pl11` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT.

Para a sua instalação, nada muda. O instalador só funciona sem `config.php` e com banco vazio, e o assistente só aparece em instalações novas.

## O que entra
- **`app/core/install.php`:** a receita de instalação. É usada pelo comando e, mais tarde, pelo instalador web com código de instalação.
  - Conferências: PHP ≥ 8.3, extensões (pdo_mysql, sodium, mbstring, gd, zlib, json, posix), ausência de `config.php`, `storage/` gravável e `schema.sql` presente.
  - **Recusa** quando existe `config.php` ou quando o banco tem qualquer tabela. Nunca apaga dados.
  - Ordem:
    1. pastas de `storage/` (`secrets` 0700, as outras 0750);
    2. `schema.sql`;
    3. posições do CMR;
    4. os dados da 009 que não estão no `schema.sql` nem no CSV (campo `g_u2` "Carton(s)" e posição do `g_v2`), seguidos do registro de 001–009 como aplicadas, porque o `schema.sql` já as incorpora, igual ao instalador original;
    5. migrações 010+, pelo mesmo `run_pending_migrations()` das atualizações;
    6. configurações (`setup_wizard_pending=1`, `admin_2fa_required=1`);
    7. primeiro admin;
    8. chave do 2FA;
    9. dados de demonstração, se pedidos;
    10. histórico "Installed".
  - **Primeiro admin:** senha temporária de 16 caracteres, sem caracteres parecidos (0/O, 1/l/I), mostrada uma única vez. Fica com `must_change_pw=1` e é obrigado a configurar o 2FA. O login vai para `protected_user_logins`.
  - **`config.php` é gravado por último**, com permissão 0640. O conteúdo completo vai primeiro para um arquivo temporário, e depois `link()` cria o `config.php` de uma vez só, falhando se já existir qualquer coisa no caminho. Se algo falhar antes, o site não fica "configurado pela metade". A mensagem explica como esvaziar o banco e tentar de novo.
  - Conferência final: todas as migrações registradas, admin com troca obrigatória, posições do CMR, três papéis padrão, chave do 2FA com 600 e `config.php` sem leitura por outros usuários.
- **`bin/fncontrol-install.php`:** o comando.
  - Funciona só pela linha de comando (pela web responde 404) e **sempre** recusa rodar como root, sem opção para contornar.
  - Pode perguntar tudo ou receber as respostas por opções (`--yes`), em en/pt/nl (`--lang`).
  - `--check` só confere, inclusive se o banco está acessível e vazio, e não instala nada.
  - A **senha do banco nunca é aceita como opção**, porque ficaria no histórico e na lista de processos. Ela é digitada sem aparecer, ou lida de `FNCONTROL_DB_PASS`.
  - No fim mostra endereço, login, senha temporária, a linha do cron de limpeza e o lembrete de guardar uma cópia do `totp.key` fora do servidor.
- **Modo demonstração (`--demo`):**
  - remetente "Demo Warehouse B.V." em Rotterdam;
  - 3 transportadoras e 6 clientes fictícios;
  - 4 envios criados pelo mesmo `save_shipment()` da tela, com numeração manual e em nome do admin;
  - nenhum dado real.
- **Assistente de primeiro acesso (`p=setup`):**
  - só para admin, só quando `setup_wizard_pending=1`, e depois da troca de senha e do 2FA;
  - três passos: (1) empresa remetente e prefixo do número do envio, (2) local de emissão (caixa 21) com link para a calibração do CMR, (3) impressora de etiquetas;
  - "Pular" e "Concluir" fecham o assistente, e os dois ficam registrados no histórico, assim como as configurações salvas;
  - instalações existentes não têm a configuração, então nunca veem o assistente.
- **Fuso horário:** o sistema passa a usar o `app.timezone` do `config.php`, que é o que o instalador original gravava (`Europe/Amsterdam`). Se faltar ou for inválido, usa Amsterdã. Antes, Amsterdã estava fixo no código.
- 92 textos novos em en/pt/nl e o CSS dos passos do assistente.

## Correções da revisão (ChatGPT)
- **Root:** a opção `--allow-root` foi removida, e o comando sempre recusa `posix_geteuid() === 0`. Sem a extensão posix, ele também recusa (`install_err_posix`), porque não consegue confirmar o usuário; a posix entrou nas conferências.
- **`config.php` como link simbólico:** um link quebrado faz `file_exists()` responder falso. Agora a conferência e a gravação também usam `is_link()`, e o `rename()` final só acontece se o caminho continuar livre.
- **Corrida na gravação do `config.php`:** no Linux, `rename()` substitui o destino sem avisar. A gravação agora usa `link()`, que falha com EEXIST se o caminho já existir (arquivo, pasta ou link, inclusive quebrado). Não há alternativa de propósito: se o sistema de arquivos não aceitar hard links, o instalador para (`install_err_config_link`) e apaga o temporário, em vez de criar um `config.php` que ficaria visível antes de estar completo. Provado com 8 processos gravando ao mesmo tempo: a versão anterior deixou dois gravarem numa de cinco rodadas; a nova deixou sempre só um, em 13 rodadas.
- **Dados da 009:** o instalador marcava a 009 como aplicada, mas o campo `g_u2` não está no `schema.sql` nem no `data/cmr_field_positions_mm.csv`. Agora os comandos da `009_cmr_carton_unit.sql` (`INSERT IGNORE` e `UPDATE`, que podem rodar de novo) executam depois da importação das posições e antes do registro de 001–009. Observação: o PDF lê as posições de `app/data/cmr_field_positions_mm.csv`, e não da tabela `cmr_fields`, então a impressão não era afetada; a correção deixa o banco igual ao de uma instalação atualizada.

## Testes
- `v140pl1_installer_test.php` (47 checagens):
  - conferências e cada recusa (PHP antigo, extensão faltando, `config.php` existente, banco com tabelas);
  - validação das respostas;
  - senha temporária;
  - `config.php` lido de volta, inclusive senha com aspas;
  - gravação atômica 0640 que nunca sobrescreve;
  - divisão do `schema.sql`;
  - **ordem completa** do `install_run()` num banco simulado, com só 001–009 marcadas;
  - link simbólico quebrado no lugar do `config.php`, recusado na conferência e na gravação;
  - corrida com 8 processos criando o `config.php` ao mesmo tempo: só um grava e ninguém substitui;
  - sem gravação no lugar como alternativa ao `link()`;
  - campos do CMR: o CSV mais os dados da 009, rodados de verdade em SQLite, resultam no `g_u2` na posição de uma instalação atualizada;
  - admin com hash da senha mostrada;
  - modo demonstração;
  - comando recusando `--db-pass`, sempre recusando root e recusando quando não há posix;
  - `--help` sem `config.php`;
  - todos os textos nos três idiomas.
- `v140pl1_setup_wizard_test.php` (13 checagens).
- `v127pl21_changelog_test.php` agora segue a versão real do arquivo VERSION (antes supunha 1.3.0).
- Rodado de verdade aqui numa cópia descartável, sem MariaDB:
  - parou na conexão com o banco sem criar `storage/` nem `config.php`;
  - recusou root;
  - no modo interativo, mostrou os erros de validação antes de pedir a senha.
- `composer test`: lint 180/180, testes 109/109 (instalador com 47 checagens). O PHPStan roda no servidor.

## Teste real no servidor (pasta e banco descartáveis, sem tocar no sistema em uso)
1. **CloudPanel → Databases → Add Database:** banco `fncmr_installtest`, usuário `fncmr_installtest` e senha gerada pelo CloudPanel.
2. Copiar o código instalado para uma pasta fora da web, **sem** `config.php` e **sem** `storage/`:
   ```
   sudo -u fnsolutions-cmr -H bash -c 'rsync -a --exclude config.php --exclude storage --exclude install.lock --exclude vendor /home/fnsolutions-cmr/htdocs/cmr.fnsolutions.online/ /home/fnsolutions-cmr/install-test/'
   ```
3. Instalar com demonstração:
   ```
   sudo -u fnsolutions-cmr -H bash -c 'cd /home/fnsolutions-cmr/install-test && php bin/fncontrol-install.php --lang=pt --demo'
   ```
   Respostas: servidor `127.0.0.1`, porta `3306`, banco e usuário `fncmr_installtest`, endereço `https://teste.fnsolutions.online` (só é gravado, nada é publicado), fuso `Europe/Amsterdam`, um login e nome de teste, e a senha do banco.
4. Esperado: todas as linhas com ✓, "Instalação concluída", senha temporária mostrada.
5. Rodar de novo o mesmo comando: ele deve **recusar**, porque já existe `config.php`.
6. Limpeza: apagar o banco no CloudPanel e rodar `sudo -u fnsolutions-cmr -H rm -rf /home/fnsolutions-cmr/install-test`.
