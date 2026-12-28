<?php

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

require_once __DIR__ . '/db.php';

function jsonResponse(int $statusCode, array $payload): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function addLog(PDO $pdo, int $orderId, string $description): void
{
    $safeText = function_exists('mb_substr')
        ? mb_substr($description, 0, 255)
        : substr($description, 0, 255);

    $stmt = $pdo->prepare(
        'INSERT INTO order_logs (order_id, event_description) VALUES (?, ?)'
    );
    $stmt->execute([$orderId, $safeText]);
}

function formatBRL(float $value): string
{
    return 'R$ ' . number_format($value, 2, ',', '.');
}

function ensureDemoUsers(PDO $pdo): void
{
    $count = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($count > 0) {
        return;
    }

    $stmt = $pdo->prepare(
        'INSERT IGNORE INTO users (name, username, password_hash, role) VALUES (?, ?, ?, ?)'
    );
    $stmt->execute(['Vendedor Demo', 'vendedor', password_hash('vendedor123', PASSWORD_DEFAULT), 'VENDEDOR']);
    $stmt->execute(['Gerente Demo', 'gerente', password_hash('gerente123', PASSWORD_DEFAULT), 'GERENTE']);
}

$method = $_SERVER['REQUEST_METHOD'];

try {
    $pdo = getConnection();
    ensureDemoUsers($pdo);

    if ($method === 'GET' && ($_GET['action'] ?? '') === 'me') {
        $user = $_SESSION['user'] ?? null;
        jsonResponse(200, [
            'authenticated' => $user !== null,
            'user'          => $user,
        ]);
    }

    if ($method === 'POST') {
        $rawBody = file_get_contents('php://input');
        $input = json_decode($rawBody ?: '', true);

        if (!is_array($input)) {
            throw new InvalidArgumentException('Corpo da requisição JSON inválido.', 400);
        }

        $action = $input['action'] ?? '';

        if ($action === 'login') {
            $username = strtolower(trim((string)($input['username'] ?? '')));
            $password = (string)($input['password'] ?? '');

            if ($username === '' || $password === '') {
                throw new InvalidArgumentException('Informe usuário e senha.', 422);
            }

            $stmt = $pdo->prepare(
                'SELECT id, name, username, password_hash, role FROM users WHERE username = ? LIMIT 1'
            );
            $stmt->execute([$username]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password_hash'])) {
                throw new RuntimeException('Usuário ou senha inválidos.', 401);
            }

            session_regenerate_id(true);
            $_SESSION['user'] = [
                'id'       => (int)$user['id'],
                'name'     => $user['name'],
                'username' => $user['username'],
                'role'     => $user['role'],
            ];

            jsonResponse(200, [
                'message' => 'Login realizado com sucesso.',
                'user'    => $_SESSION['user'],
            ]);
        }

        if ($action === 'register') {
            $name     = trim((string)($input['name'] ?? ''));
            $username = strtolower(trim((string)($input['username'] ?? '')));
            $password = (string)($input['password'] ?? '');

            if (strlen($name) < 2) {
                throw new InvalidArgumentException('Informe seu nome (mínimo 2 caracteres).', 422);
            }
            if (!preg_match('/^[a-z0-9._-]{3,30}$/', $username)) {
                throw new InvalidArgumentException('O usuário deve ter entre 3 e 30 caracteres (letras sem acento, números, ., _ ou -).', 422);
            }
            if (strlen($password) < 6) {
                throw new InvalidArgumentException('A senha deve ter pelo menos 6 caracteres.', 422);
            }

            // Cadastro público sempre entra como VENDEDOR (nunca GERENTE)
            $hash = password_hash($password, PASSWORD_DEFAULT);
            try {
                $stmt = $pdo->prepare(
                    'INSERT INTO users (name, username, password_hash, role) VALUES (?, ?, ?, ?)'
                );
                $stmt->execute([$name, $username, $hash, 'VENDEDOR']);
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? null) === 1062) {
                    throw new InvalidArgumentException('Este nome de usuário já está em uso.', 422);
                }
                throw $e;
            }

            session_regenerate_id(true);
            $_SESSION['user'] = [
                'id'       => (int)$pdo->lastInsertId(),
                'name'     => $name,
                'username' => $username,
                'role'     => 'VENDEDOR',
            ];

            jsonResponse(201, [
                'message' => 'Conta criada com perfil VENDEDOR.',
                'user'    => $_SESSION['user'],
            ]);
        }

        if ($action === 'logout') {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', [
                    'expires'  => time() - 42000,
                    'path'     => $params['path'],
                    'domain'   => $params['domain'],
                    'secure'   => $params['secure'],
                    'httponly' => $params['httponly'],
                    'samesite' => $params['samesite'] ?? 'Lax',
                ]);
            }
            session_destroy();
            jsonResponse(200, ['message' => 'Logout realizado.']);
        }
    }

    $currentUser = $_SESSION['user'] ?? null;
    if (!$currentUser) {
        jsonResponse(401, ['error' => 'Acesso não autorizado. Faça login para continuar.']);
    }

    if ($method === 'GET') {
        $products = $pdo->query(
            'SELECT id, name, price, stock FROM products ORDER BY id ASC'
        )->fetchAll();

        $orders = $pdo->query(
            'SELECT o.id, o.product_id, p.name AS product_name, o.qty, o.unit_price, o.discount_pct,
                    o.gross_total, o.net_total, o.status, o.created_at
             FROM orders o
             INNER JOIN products p ON p.id = o.product_id
             ORDER BY o.id DESC'
        )->fetchAll();

        $logs = $pdo->query(
            'SELECT id, order_id, event_description, created_at
             FROM order_logs
             ORDER BY id DESC
             LIMIT 15'
        )->fetchAll();

        jsonResponse(200, [
            'products' => $products,
            'orders'   => $orders,
            'logs'     => $logs,
        ]);
    }

    if ($method === 'POST') {
        $action = $input['action'] ?? '';

        if ($action === 'create_order') {
            $productIdRaw = $input['product_id'] ?? null;
            $qtyRaw       = $input['qty'] ?? null;
            $discountRaw  = $input['discount_pct'] ?? 0;

            if (!is_numeric($productIdRaw) || (int)$productIdRaw <= 0) {
                throw new InvalidArgumentException('Selecione um produto válido.', 422);
            }
            if (!is_numeric($qtyRaw) || (int)$qtyRaw != $qtyRaw || (int)$qtyRaw <= 0) {
                throw new InvalidArgumentException('A quantidade deve ser um número inteiro maior que zero.', 422);
            }
            if (!is_numeric($discountRaw)) {
                throw new InvalidArgumentException('Informe um percentual de desconto válido.', 422);
            }

            $productId   = (int)$productIdRaw;
            $qty         = (int)$qtyRaw;
            $discountPct = round((float)$discountRaw, 2);

            if ($discountPct < 0) {
                throw new InvalidArgumentException('O desconto não pode ser negativo.', 422);
            }
            if ($discountPct > 30) {
                throw new InvalidArgumentException(
                    'Desconto bloqueado: o teto máximo permitido pelo sistema é de 30%.',
                    422
                );
            }

            $pdo->beginTransaction();

            $stmtProduct = $pdo->prepare(
                'SELECT id, name, price, stock FROM products WHERE id = ? FOR UPDATE'
            );
            $stmtProduct->execute([$productId]);
            $product = $stmtProduct->fetch();

            if (!$product) {
                throw new RuntimeException('Produto não encontrado.', 404);
            }

            $available = (int)$product['stock'];
            if ($qty > $available) {
                throw new InvalidArgumentException(
                    "Estoque insuficiente para {$product['name']}. Disponível: {$available} unidade(s).",
                    422
                );
            }

            $unitPrice  = (float)$product['price'];
            $grossTotal = round($unitPrice * $qty, 2);
            $netTotal   = round($grossTotal * (1 - ($discountPct / 100)), 2);
            $status     = $discountPct > 10 ? 'AGUARDANDO_APROVACAO' : 'APROVADO';

            $stmtStock = $pdo->prepare('UPDATE products SET stock = stock - ? WHERE id = ?');
            $stmtStock->execute([$qty, $productId]);

            $stmtOrder = $pdo->prepare(
                'INSERT INTO orders (product_id, qty, unit_price, discount_pct, gross_total, net_total, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmtOrder->execute([
                $productId,
                $qty,
                $unitPrice,
                $discountPct,
                $grossTotal,
                $netTotal,
                $status,
            ]);

            $orderId = (int)$pdo->lastInsertId();
            $reason = $status === 'APROVADO'
                ? 'Aprovado automaticamente.'
                : 'Enviado para alçada (desconto > 10%).';

            addLog(
                $pdo,
                $orderId,
                "[{$currentUser['username']}] Criado: {$qty}x {$product['name']} | Desc.: {$discountPct}% | Líquido: " . formatBRL($netTotal) . " — {$reason}"
            );

            $pdo->commit();

            jsonResponse(201, [
                'message'  => $status === 'APROVADO'
                    ? "Pedido #{$orderId} aprovado e estoque baixado."
                    : "Pedido #{$orderId} aguardando aprovação gerencial (estoque reservado).",
                'order_id' => $orderId,
                'status'   => $status,
            ]);
        }

        if ($action === 'approve_order' || $action === 'reject_order') {
            if (($currentUser['role'] ?? '') !== 'GERENTE') {
                throw new RuntimeException(
                    'Acesso negado: apenas usuários com perfil GERENTE podem aprovar ou reprovar alçada.',
                    403
                );
            }

            $orderId = isset($input['order_id']) && is_numeric($input['order_id'])
                ? (int)$input['order_id']
                : 0;

            if ($orderId <= 0) {
                throw new InvalidArgumentException('ID do pedido inválido.', 422);
            }

            $pdo->beginTransaction();

            $stmtOrder = $pdo->prepare(
                'SELECT id, product_id, qty, status FROM orders WHERE id = ? FOR UPDATE'
            );
            $stmtOrder->execute([$orderId]);
            $order = $stmtOrder->fetch();

            if (!$order) {
                throw new RuntimeException('Pedido não encontrado.', 404);
            }

            if ($order['status'] !== 'AGUARDANDO_APROVACAO') {
                throw new InvalidArgumentException(
                    "Transição inválida: o pedido #{$orderId} já está com status {$order['status']}.",
                    422
                );
            }

            if ($action === 'approve_order') {
                $stmtUpdate = $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?');
                $stmtUpdate->execute(['APROVADO', $orderId]);
                addLog($pdo, $orderId, "[{$currentUser['username']}] Alçada aprovada. Pedido confirmado.");
                $message = "Pedido #{$orderId} aprovado com sucesso.";
            } else {
                $stmtUpdate = $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?');
                $stmtUpdate->execute(['REPROVADO', $orderId]);

                $stmtRestore = $pdo->prepare('UPDATE products SET stock = stock + ? WHERE id = ?');
                $stmtRestore->execute([(int)$order['qty'], (int)$order['product_id']]);

                addLog(
                    $pdo,
                    $orderId,
                    "[{$currentUser['username']}] Reprovado na alçada. Estoque de {$order['qty']} un. estornado."
                );
                $message = "Pedido #{$orderId} reprovado e estoque devolvido.";
            }

            $pdo->commit();

            jsonResponse(200, ['message' => $message]);
        }

        if ($action === 'update_order') {
            if (($currentUser['role'] ?? '') !== 'GERENTE') {
                throw new RuntimeException(
                    'Acesso negado: apenas usuários com perfil GERENTE podem alterar pedidos.',
                    403
                );
            }

            $orderId      = isset($input['order_id']) && is_numeric($input['order_id']) ? (int)$input['order_id'] : 0;
            $productIdRaw = $input['product_id'] ?? null;
            $qtyRaw       = $input['qty'] ?? null;
            $discountRaw  = $input['discount_pct'] ?? 0;

            if ($orderId <= 0) {
                throw new InvalidArgumentException('ID do pedido inválido.', 422);
            }
            if (!is_numeric($productIdRaw) || (int)$productIdRaw <= 0) {
                throw new InvalidArgumentException('Selecione um produto válido.', 422);
            }
            if (!is_numeric($qtyRaw) || (int)$qtyRaw != $qtyRaw || (int)$qtyRaw <= 0) {
                throw new InvalidArgumentException('A quantidade deve ser um número inteiro maior que zero.', 422);
            }
            if (!is_numeric($discountRaw)) {
                throw new InvalidArgumentException('Informe um percentual de desconto válido.', 422);
            }

            $newProductId = (int)$productIdRaw;
            $newQty       = (int)$qtyRaw;
            $newDiscount  = round((float)$discountRaw, 2);

            if ($newDiscount < 0) {
                throw new InvalidArgumentException('O desconto não pode ser negativo.', 422);
            }
            if ($newDiscount > 30) {
                throw new InvalidArgumentException(
                    'Desconto bloqueado: o teto máximo permitido pelo sistema é de 30%.',
                    422
                );
            }

            $pdo->beginTransaction();

            $stmtOrder = $pdo->prepare(
                'SELECT id, product_id, qty, discount_pct, net_total, status FROM orders WHERE id = ? FOR UPDATE'
            );
            $stmtOrder->execute([$orderId]);
            $order = $stmtOrder->fetch();

            if (!$order) {
                throw new RuntimeException('Pedido não encontrado.', 404);
            }

            if ($order['status'] === 'REPROVADO') {
                throw new InvalidArgumentException(
                    'Pedidos reprovados não podem ser alterados pois o estoque já foi estornado.',
                    422
                );
            }

            $oldProductId = (int)$order['product_id'];
            $oldQty       = (int)$order['qty'];
            $oldDiscount  = (float)$order['discount_pct'];
            $oldNetTotal  = (float)$order['net_total'];

            if (
                $oldProductId === $newProductId
                && $oldQty === $newQty
                && abs($oldDiscount - $newDiscount) < 0.001
            ) {
                $pdo->commit();
                jsonResponse(200, ['message' => "Nenhuma alteração detectada no pedido #{$orderId}."]);
            }

            $lockIds = array_values(array_unique([$oldProductId, $newProductId]));
            sort($lockIds);
            $placeholders = implode(',', array_fill(0, count($lockIds), '?'));
            $stmtProducts = $pdo->prepare(
                "SELECT id, name, price, stock FROM products WHERE id IN ({$placeholders}) ORDER BY id ASC FOR UPDATE"
            );
            $stmtProducts->execute($lockIds);

            $productsById = [];
            foreach ($stmtProducts->fetchAll() as $row) {
                $productsById[(int)$row['id']] = $row;
            }

            if (!isset($productsById[$newProductId])) {
                throw new RuntimeException('Produto não encontrado.', 404);
            }

            $oldProduct = $productsById[$oldProductId];
            $newProduct = $productsById[$newProductId];

            if ($oldProductId === $newProductId) {
                $available = (int)$newProduct['stock'] + $oldQty;
                if ($newQty > $available) {
                    throw new InvalidArgumentException(
                        "Estoque insuficiente para {$newProduct['name']}. Disponível para esta alteração: {$available} unidade(s).",
                        422
                    );
                }
                $updatedStock = $available - $newQty;
                $stmtStock = $pdo->prepare('UPDATE products SET stock = ? WHERE id = ?');
                $stmtStock->execute([$updatedStock, $newProductId]);
            } else {
                $available = (int)$newProduct['stock'];
                if ($newQty > $available) {
                    throw new InvalidArgumentException(
                        "Estoque insuficiente para {$newProduct['name']}. Disponível: {$available} unidade(s).",
                        422
                    );
                }
                $stmtRestore = $pdo->prepare('UPDATE products SET stock = stock + ? WHERE id = ?');
                $stmtRestore->execute([$oldQty, $oldProductId]);

                $stmtDeduct = $pdo->prepare('UPDATE products SET stock = stock - ? WHERE id = ?');
                $stmtDeduct->execute([$newQty, $newProductId]);
            }

            $unitPrice  = (float)$newProduct['price'];
            $grossTotal = round($unitPrice * $newQty, 2);
            $netTotal   = round($grossTotal * (1 - ($newDiscount / 100)), 2);

            $stmtUpdate = $pdo->prepare(
                'UPDATE orders
                 SET product_id = ?, qty = ?, unit_price = ?, discount_pct = ?, gross_total = ?, net_total = ?
                 WHERE id = ?'
            );
            $stmtUpdate->execute([
                $newProductId,
                $newQty,
                $unitPrice,
                $newDiscount,
                $grossTotal,
                $netTotal,
                $orderId,
            ]);

            addLog(
                $pdo,
                $orderId,
                "[{$currentUser['username']}] Alterado: {$oldQty}x {$oldProduct['name']} ({$oldDiscount}%) -> {$newQty}x {$newProduct['name']} ({$newDiscount}%) | Líq.: "
                . formatBRL($oldNetTotal) . ' -> ' . formatBRL($netTotal)
            );

            $pdo->commit();

            jsonResponse(200, ['message' => "Pedido #{$orderId} alterado com sucesso e estoque reconciliado."]);
        }

        throw new InvalidArgumentException('Ação não reconhecida.', 400);
    }

    jsonResponse(405, ['error' => 'Método HTTP não permitido.']);
} catch (InvalidArgumentException | RuntimeException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $code = $e->getCode();
    $httpCode = (is_int($code) && $code >= 400 && $code < 600) ? $code : 422;
    jsonResponse($httpCode, ['error' => $e->getMessage()]);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    jsonResponse(500, ['error' => 'Erro de banco de dados. Confira as credenciais e se as tabelas (incluindo users) foram criadas.']);
}
