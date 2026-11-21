# fnControl v1.2.7-pl10 — Revisão de clientes no menu do celular

- **Version:** `1.2.7-pl10` · **Requires:** `1.2.7-pl9` · **Migration:** nenhuma
- No celular (até 700 px) o menu lateral some e a navegação usa a barra inferior com "Mais". A pl7 adicionou "Revisão de clientes" só ao menu lateral.
- Adicionado o item ao menu "Mais" do celular, logo após Transportadoras, visível só com `customers.review` (Admin).
- Teste novo: `tests/v127pl10_mobile_review_nav_test.php`. Suíte: 78/78 (`admin_view_action_test.php` intermitente, passa ao repetir).
