# fnControl v1.3.0-pl4 — Correções achadas pelo PHPStan

- **Version:** `1.3.0-pl4` · **Requires:** `1.3.0-pl3` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT. Primeira execução do `composer test` com PHPStan no servidor.

## O que o PHPStan achou (nível 1, 10 avisos)
- **Erro real 1 — logo do sistema:** em `store_system_brand_upload()` (Configurações) a variável `$root` não existia dentro da função, então o arquivo ia para `/storage/uploads` na raiz do servidor (sem permissão → upload falhava). Corrigido com `dirname(__DIR__,2)`.
- **Erro real 2 — cliente criado à mão:** a chave de identidade (detecção de duplicados) era gravada com `$pc`, variável inexistente, ou seja, **sem o CEP/cidade**. Agora usa `$postcodeCity`. Clientes já criados assim ganham a chave certa na próxima edição ou na verificação em lote.
- Limpeza: `?? []` / `?? false` em variáveis que sempre existem (`users.php`, `login.php`).
- Falsos alarmes (FPDF, QRcode, `QR_ECLEVEL_M`): as bibliotecas estavam excluídas também da descoberta de classes. `phpstan.neon` agora as exclui só da análise, e `phpstan-bootstrap.php` carrega as constantes do QR.
- Teste do +1 das referências falhava no servidor porque lá não há Node: agora pula essa parte quando o Node não existe (o mesmo que o teste da tela de leitura já fazia).

## Testes
- `v130pl3_loading_flow_test.php`: novos testes para os dois erros reais e para a configuração do PHPStan.
- `v130pl2_dock_improvements_test.php`: pula os casos que precisam de Node quando ele não está instalado.
- Suíte: 99/99 (`composer test`). PHPStan não pôde rodar aqui (sem internet); rodar no servidor.
