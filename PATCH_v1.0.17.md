# fnControl PATCH v1.0.17

- **Versão anterior exigida:** 1.0.16
- **Nova versão:** 1.0.17
- **PHP alvo:** 8.5 (sem Composer)
- **Banco:** MariaDB
- **Migração:** `012_login_attempts.sql` (idempotente)
- **2FA:** não incluído neste patch

## Alterações

### A. IP real do cliente
- `client_ip()` agora considera `CF-Connecting-IP` somente quando `REMOTE_ADDR` corresponde exatamente a um IP listado em `trusted_proxies`.
- Endereços recebidos são validados com `FILTER_VALIDATE_IP`; cabeçalho inválido ou proxy não confiável é ignorado.
- Configurações permite editar `trusted_proxies`, separados por vírgula. Padrão quando ainda não configurado: `127.0.0.1,::1,10.97.0.1`.
- Integridade exibe `REMOTE_ADDR`, se ele é proxy confiável e o IP final detectado.
- `client_ip($server, $trustedProxies)` aceita argumentos opcionais para testes CLI sem banco; chamadas normais continuam sem argumentos.

### B. Bloqueio de tentativas de login
- Nova tabela `login_attempts`, com os campos solicitados e índices por IP/data e login/data.
- Migração `012_login_attempts.sql` usa `CREATE TABLE IF NOT EXISTS`.
- A rotina de login remove registros com mais de 30 dias.
- São contadas apenas falhas dos últimos 15 minutos:
  - 5 falhas do mesmo IP + login bloqueiam esse par enquanto o limite permanecer atingido;
  - 20 falhas do mesmo IP, independentemente do login, bloqueiam o IP enquanto o limite permanecer atingido;
  - a partir de 30 falhas do mesmo login, vindas de qualquer IP, aplica atraso progressivo de 1 a 5 segundos por tentativa, sem bloqueio permanente da conta.
- Mensagens não revelam se o login existe. Falhas de senha, usuário inexistente, conta desativada e conta legada temporariamente bloqueada usam a mesma mensagem genérica.
- Login bem-sucedido registra o sucesso e limpa as falhas do par IP + login.
- Bloqueios e desbloqueios são registrados no Histórico.
- Admin (role `admin`) tem controles CSRF para desbloquear o par IP + login ou todas as tentativas de um IP na tela Usuários.
- O campo legado `users.locked_until` continua sendo respeitado enquanto um bloqueio antigo ainda estiver vigente, mas a rotina nova não cria novos bloqueios por conta.

### Arquivos
- `app/core/auth.php`
- `app/core/helpers.php`
- `app/views/settings.php`
- `app/views/integrity.php`
- `app/views/users.php`
- `app/views/history.php`
- `lang/en.php`, `lang/pt.php`, `lang/nl.php`
- `sql/migrations/012_login_attempts.sql`
- `sql/schema.sql` (inclui a tabela para instalações novas)
- `tests/client_ip_test.php`
- `VERSION`, `CHANGELOG.md`, `CHECKSUMS.sha256`

## 1. Testado aqui

Ambiente disponível nesta execução: PHP CLI **8.4.24** e Node **22.16.0**. O PHP 8.5 solicitado não estava instalado nesta estação; portanto, o lint local não é declarado como execução em PHP 8.5.

- `php -l` em todos os **49 arquivos PHP** do pacote: **49/49 sem erros**.
- `node --check public/assets/app.js`: aprovado (o JavaScript não foi alterado neste patch).
- `php tests/client_ip_test.php`: **8 testes aprovados, 0 falhas**.
  - CF-Connecting-IP forjado de REMOTE_ADDR não confiável é ignorado.
  - Proxy confiável com CF-Connecting-IP válido retorna o IP informado.
  - Cabeçalho inválido é ignorado.
  - Rede privada não listada não é confiável automaticamente.
  - Proxy IPv6 confiável funciona.
  - REMOTE_ADDR ausente ou inválido é recusado.
  - Lista de proxies valida, remove entradas inválidas e elimina duplicatas.
- Hashes SHA-256 dos arquivos listados no manifest e do ZIP: verificados durante a montagem.
- Estrutura do ZIP e caminhos: verificados; sem `config.php`, `storage/`, `install.lock`, caminhos absolutos, `..` ou symlinks.
- Migração: inspeção estática confirma `CREATE TABLE IF NOT EXISTS`. **Não foi executada contra MariaDB nesta sessão.**

### Como executar o teste CLI no servidor

A partir da raiz do fnControl:

```bash
php tests/client_ip_test.php
```

Resultado esperado: `8 tests, 0 failures`.

## 2. Pendente em produção / homologação

1. **Aplicar o patch:** atualizar de 1.0.16 para 1.0.17 pelo atualizador. Resultado esperado: atualização concluída, sem modo manutenção residual.
2. **Confirmar migração MariaDB:** verificar `SHOW TABLES LIKE 'login_attempts';`, `SHOW INDEX FROM login_attempts;` e `SELECT version FROM schema_migrations WHERE version='012_login_attempts.sql';`. Resultado esperado: tabela presente, dois índices compostos e uma linha da migração.
3. **Repetibilidade da migração:** em homologação, confirmar que reaplicar o SQL `CREATE TABLE IF NOT EXISTS` não falha. Não apagar a tabela de produção para testar.
4. **Proxy / túnel:** abrir Integridade. Conferir `REMOTE_ADDR`, indicador de proxy confiável e IP final. Com a configuração padrão, `10.97.0.1` deve ser confiável; ajustar `trusted_proxies` em Configurações somente com o IP real do proxy observado. Resultado esperado: IP final corresponde ao cliente real visto pelo Cloudflare.
5. **Cabeçalho forjado:** fazer uma requisição de teste diretamente por uma origem que não esteja em `trusted_proxies`, enviando um `CF-Connecting-IP` falso. Resultado esperado: Integridade/IP registrado continua usando `REMOTE_ADDR`, ignorando o cabeçalho.
6. **Bloqueio IP + login:** em homologação, errar a senha cinco vezes para o mesmo par IP/login e tentar pela sexta vez. Resultado esperado: mensagem genérica de muitas tentativas, com tempo restante; nenhuma indicação de existência do usuário.
7. **Isolamento do par:** repetir a tentativa a partir de outro IP. Resultado esperado: o segundo IP não é bloqueado pelo limite do primeiro par.
8. **Bloqueio por IP:** em homologação, acumular 20 falhas no mesmo IP usando logins variados. Resultado esperado: novas tentativas desse IP são bloqueadas, mesmo com outro login.
9. **Atraso por login:** em homologação, acumular 30 falhas para o mesmo login por IPs diferentes. Resultado esperado: tentativas seguintes recebem atraso progressivo de 1 a 5 segundos, sem bloqueio definitivo do login.
10. **Login válido:** autenticar corretamente depois de falhas abaixo do limite. Resultado esperado: login concluído, registro `success=1` e falhas anteriores do mesmo IP + login removidas.
11. **Desbloqueio Admin:** na tela Usuários, desbloquear um par IP/login e depois um IP. Resultado esperado: falhas correspondentes removidas; cada ação aparece no Histórico. Confirmar que um usuário sem role `admin` não consegue executar essas ações mesmo enviando POST manual.
12. **Limpeza de 30 dias:** inserir em homologação uma tentativa com `created_at` anterior a 30 dias, executar uma tentativa de login e consultar a tabela. Resultado esperado: registro antigo removido pela rotina de login.
13. **Mensagens genéricas:** testar login inexistente, senha incorreta e usuário desativado. Resultado esperado: mesma mensagem de credenciais inválidas.

**Não testado nesta execução:** MariaDB real, sessão web real, requisições concorrentes, integração efetiva com o Cloudflare Tunnel/Cloudflare e os fluxos de login completos em navegador. Não considerar esses itens aprovados até concluir a lista acima.
