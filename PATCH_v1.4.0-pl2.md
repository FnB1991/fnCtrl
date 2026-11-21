# fnControl v1.4.0-pl2 — Dois arquivos antigos sem dados da empresa

- **Version:** `1.4.0-pl2` · **Requires:** `1.4.0-pl1` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT.

## Por quê
No servidor, o `composer test` da pl1 falhou só no `v130pl11_no_company_data_test.php`. Ele achou o nome da empresa em dois arquivos de versões antigas, que continuam no servidor mas não vinham nos pacotes recentes:
- `PATCH_v1.0.2.md`
- `LICENSES.md`

Nada muda no funcionamento.

## O que muda
- **`PATCH_v1.0.2.md`:** as três menções ao logo fixo da empresa viram texto neutro. O resto da nota antiga continua igual.
- **`LICENSES.md` reescrito**, agora com a lista real dos componentes de terceiros:
  - FPDF 1.9 (`app/Lib/FPDF/license.txt`);
  - PHP QR Code 1.1.4 (LGPL 3.0+, `app/Lib/QR/LICENSE`);
  - jsQR (Apache 2.0);
  - fonte Inter (OFL 1.1, `public/assets/fonts/OFL.txt`).
- O texto antigo citava o logo da empresa e as listas de clientes e transportadoras, que já saíram na pl11.
- **Novo `public/assets/vendor/jsQR.LICENSE`:** o texto integral da Apache License 2.0, ao lado do `jsQR.js`, que não traz cabeçalho de licença. A cópia é a oficial do Ubuntu (`/usr/share/common-licenses/Apache-2.0`), sem nenhuma mudança: 11.358 bytes, MD5 `3b83ef96387f14655fc854ddc3c6bd57`, idêntica à `LICENSE-2.0.txt` da Apache.
- Os dois arquivos passam a fazer parte do código-fonte, então os próximos pacotes também os trazem.

## Correção da revisão (ChatGPT)
- O `LICENSES.md` apontava para o `jsQR.LICENSE`, que ainda não existia. Agora o arquivo vem no pacote, e o `LICENSES.md` aponta para ele.

## Testes
- Novo `v140pl2_licenses_test.php`:
  - todo arquivo de licença citado no `LICENSES.md` existe;
  - o `jsQR.LICENSE` é a Apache 2.0 integral (tamanho e trechos do início e do fim);
  - cada biblioteca incluída tem uma linha no `LICENSES.md`.
`composer test` local: lint 181/181, testes 110/110. No servidor, o `v130pl11_no_company_data_test.php` deve passar.
