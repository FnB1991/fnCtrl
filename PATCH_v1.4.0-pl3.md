# fnControl v1.4.0-pl3 — Fonte corrigida e tela de Configurações

- **Version:** `1.4.0-pl3` · **Requires:** `1.4.0-pl2` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT.

## Defeito da fonte (todas as telas)
O arquivo `public/assets/fonts/Inter-Variable.woff2` estava declarado para os pesos 100 a 900, mas só faz variar uma parte das letras. Nos pesos 600 e 700, usados em títulos, rótulos e negrito:
- a mesma palavra mistura letras grossas e finas ("**E**mpresa", "Co**n**fi**g**urações");
- os dois-pontos depois de letras viram um ponto só ("Logo do sistema· PNG", "14·00" no campo de data e hora).

Testado no Chrome: o defeito continua mesmo com `font-synthesis:none`, ou seja, é do arquivo. O estático `Inter-Medium.woff2` sai perfeito. O defeito apareceu quando uma versão anterior removeu os arquivos estáticos SemiBold, Bold e ExtraBold para usar só a fonte variável (`pl5_security_static_test.php` confere essa remoção).

**Correção (`app.css`):** três `@font-face` para a família Inter:
- `Inter-Variable.woff2` só de 100 a 400, onde sai correto;
- `Inter-Medium.woff2` de 500 a 700;
- `Inter-Black.woff2` de 800 a 900.

Os títulos em 600/700 ficam com a espessura do Medium, um pouco mais leves que antes, mas com todas as letras iguais. Para ter um 600/700 de verdade, o caminho é substituir a fonte pelos arquivos oficiais da Inter, se você quiser.

## Configurações
- **"Verificação online: Disponível"** fica embaixo da caixinha "Verificar clientes online", alinhada com o texto dela. Antes ficava ao lado.
- As caixinhas de **Qualidade dos dados dos clientes** ficam uma por linha. Antes estavam espremidas numa linha só.
- **Textos de ajuda no lugar certo:** a explicação dos proxies confiáveis fica embaixo do campo de proxies, e a da duração da sessão embaixo do campo de duração. Antes as duas ficavam no fim da seção de qualidade dos dados.
- **Textos atualizados** em en/pt/nl:
  - a nota de qualidade dos dados não fala mais em "fila de revisão da próxima versão": agora diz que as sugestões vão para Checar clientes;
  - a da sessão diz "De 1 a 24 horas", que é o limite real, no lugar de "12 horas", que era só o valor padrão.

## Testes
- Novo `v140pl3_font_settings_layout_test.php` (17 checagens):
  - faixas de peso das três fontes e arquivos presentes;
  - etiqueta de status embaixo da caixinha;
  - caixinhas uma por linha;
  - textos de ajuda nos campos;
  - textos novos nos três idiomas.
- Prévia no Chrome do PC do trabalho, com as regras novas aplicadas só na tela: títulos e rótulos com letras iguais, dois-pontos corretos, etiqueta de status alinhada a 27 px (o mesmo início do texto da caixinha).
- `pl5_security_static_test.php`: a checagem "exatamente uma @font-face Inter de 100 a 900" virou "três @font-face Inter servidas pelo próprio site, sem fontes externas". A garantia de segurança, sem fonte vinda de fora, continua.
- `composer test` local: lint 182/182, testes 111/111.
