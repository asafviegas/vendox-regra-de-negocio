# ERP Vendas — Demonstração de Regras de Negócio

Aplicação full-stack simples desenvolvida com **PHP (PDO)**, **MySQL/MariaDB (XAMPP)**, **Vue.js 3** e **CSS** para demonstrar validações críticas de ERP no backend.

## Regras de Negócio Implementadas (`api.php`)

1. **Cálculo no servidor:** o frontend envia apenas `product_id`, `qty` e `discount_pct`; preço unitário, total bruto e líquido são sempre calculados pelo PHP.
2. **Bloqueio de estoque com transação (`FOR UPDATE`):** impede emissão acima do saldo disponível (HTTP `422`) e evita concorrência na baixa.
3. **Alçada de desconto em 3 faixas:**
   - `0%` a `10%`: pedido entra como `APROVADO` e baixa o estoque imediatamente.
   - `10,01%` a `30%`: pedido entra como `AGUARDANDO_APROVACAO` e reserva o estoque.
   - Acima de `30%`: emissão bloqueada no backend (HTTP `422`).
4. **Máquina de estados rígida:** apenas pedidos `AGUARDANDO_APROVACAO` podem ser aprovados ou reprovados.
5. **Estorno automático:** reprovar um pedido pendente devolve a quantidade reservada ao estoque dentro da mesma transação.
6. **Auditoria:** toda criação, aprovação ou reprovação grava um evento na tabela `order_logs`.

## Como rodar com XAMPP

1. Copie a pasta do projeto para `C:\xampp\htdocs\erp-vendas-regras-negocio`.
2. Abra o **XAMPP Control Panel** e clique em **Start** em **Apache** e **MySQL**.
3. Acesse `http://localhost/phpmyadmin`, clique em **SQL** (ou **Importar**) e execute o arquivo `database.sql`.
4. Abra `http://localhost/erp-vendas-regras-negocio/` no navegador.

## Configuração do banco em produção

Configure `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` e `DB_PASS` como variáveis de ambiente no serviço de hospedagem. Não inclua senhas reais no código nem no repositório. Sem essas variáveis, a aplicação usa os padrões locais do XAMPP.

## Roteiro rápido de teste

- Emitir 1 unidade com `5%` de desconto → status `APROVADO`, estoque baixado e log gravado.
- Emitir 2 unidades com `15%` de desconto → status `AGUARDANDO_APROVACAO`, estoque reservado → clicar em **Reprovar** e ver o estoque voltar automaticamente.
- Tentar emitir com `35%` de desconto → bloqueio HTTP `422` vindo do PHP.
- Tentar emitir quantidade maior que o saldo → bloqueio HTTP `422` vindo do PHP.