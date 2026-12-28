<?php

declare(strict_types=1);

ini_set('display_errors', '0');
date_default_timezone_set('America/Sao_Paulo');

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

function pdfError(int $statusCode, string $message): void
{
    http_response_code($statusCode);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

function pdfText(string $text): string
{
    $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '';
    $clean = trim($clean);

    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $clean);
        if ($converted !== false) {
            $clean = $converted;
        }
    } elseif (function_exists('mb_convert_encoding')) {
        $clean = mb_convert_encoding($clean, 'Windows-1252', 'UTF-8');
    }

    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $clean);
}

function formatBRL(float $value): string
{
    return 'R$ ' . number_format($value, 2, ',', '.');
}

function formatDateBr(string $mysqlDate): string
{
    $ts = strtotime($mysqlDate);
    return $ts !== false ? date('d/m/Y H:i', $ts) : $mysqlDate;
}

function truncateText(string $text, int $maxChars): string
{
    $lenFn = function_exists('mb_strlen') ? 'mb_strlen' : 'strlen';
    $subFn = function_exists('mb_substr') ? 'mb_substr' : 'substr';

    if ($lenFn($text) <= $maxChars) {
        return $text;
    }

    return $subFn($text, 0, max(1, $maxChars - 3)) . '...';
}

function wrapTextLines(string $text, int $maxChars = 94): array
{
    $lenFn = function_exists('mb_strlen') ? 'mb_strlen' : 'strlen';
    $subFn = function_exists('mb_substr') ? 'mb_substr' : 'substr';

    $words = preg_split('/\s+/', trim($text)) ?: [];
    $lines = [];
    $current = '';

    foreach ($words as $word) {
        if ($word === '') {
            continue;
        }
        if ($lenFn($word) > $maxChars) {
            if ($current !== '') {
                $lines[] = $current;
                $current = '';
            }
            while ($lenFn($word) > $maxChars) {
                $lines[] = $subFn($word, 0, $maxChars);
                $word = $subFn($word, $maxChars);
            }
        }

        $candidate = $current === '' ? $word : $current . ' ' . $word;
        if ($lenFn($candidate) <= $maxChars) {
            $current = $candidate;
        } else {
            $lines[] = $current;
            $current = $word;
        }
    }

    if ($current !== '') {
        $lines[] = $current;
    }

    return $lines;
}

function drawText(array &$ops, string $font, float $size, float $x, float $y, string $text, string $rgb = '0.06 0.09 0.16'): void
{
    $ops[] = sprintf('BT /%s %.1F Tf %s rg %.2F %.2F Td (%s) Tj ET', $font, $size, $rgb, $x, $y, pdfText($text));
}

$currentUser = $_SESSION['user'] ?? null;
if (!$currentUser) {
    pdfError(401, 'Acesso não autorizado. Faça login no sistema para emitir o PDF.');
}

$orderId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
if ($orderId <= 0) {
    pdfError(422, 'ID do pedido inválido.');
}

try {
    $pdo = getConnection();

    $stmtOrder = $pdo->prepare(
        'SELECT o.id, p.name AS product_name, o.qty, o.unit_price, o.discount_pct,
                o.gross_total, o.net_total, o.status, o.created_at
         FROM orders o
         INNER JOIN products p ON p.id = o.product_id
         WHERE o.id = ?
         LIMIT 1'
    );
    $stmtOrder->execute([$orderId]);
    $order = $stmtOrder->fetch();

    if (!$order) {
        pdfError(404, 'Pedido não encontrado.');
    }

    // Registra a emissão na auditoria (ignora requisições parciais de range do leitor)
    if (!isset($_SERVER['HTTP_RANGE'])) {
        $logText = "[{$currentUser['username']}] PDF do pedido emitido.";
        $stmtLogInsert = $pdo->prepare(
            'INSERT INTO order_logs (order_id, event_description) VALUES (?, ?)'
        );
        $stmtLogInsert->execute([$orderId, $logText]);
    }

    $stmtLogs = $pdo->prepare(
        'SELECT event_description, created_at
         FROM order_logs
         WHERE order_id = ?
         ORDER BY id ASC'
    );
    $stmtLogs->execute([$orderId]);
    $logs = $stmtLogs->fetchAll();
} catch (PDOException $e) {
    pdfError(500, 'Erro ao consultar o banco de dados para gerar o PDF.');
}

$status = (string)$order['status'];
if ($status === 'APROVADO') {
    $badgeBg   = '0.08 0.33 0.18';
    $badgeText = '0.53 0.94 0.67';
    $badgeX    = 448.0;
} elseif ($status === 'AGUARDANDO_APROVACAO') {
    $badgeBg   = '0.47 0.21 0.06';
    $badgeText = '0.99 0.90 0.54';
    $badgeX    = 413.0;
} else {
    $badgeBg   = '0.50 0.11 0.11';
    $badgeText = '0.99 0.65 0.65';
    $badgeX    = 444.0;
}

$generatedAt   = date('d/m/Y H:i');
$createdAt     = formatDateBr((string)$order['created_at']);
$productName   = truncateText((string)$order['product_name'], 38);
$qty           = (int)$order['qty'];
$unitPrice     = (float)$order['unit_price'];
$discountPct   = (float)$order['discount_pct'];
$grossTotal    = (float)$order['gross_total'];
$netTotal      = (float)$order['net_total'];
$discountValue = round($grossTotal - $netTotal, 2);

$ops = [];

// Cabeçalho
$ops[] = '0.06 0.09 0.16 rg 40 752 515 60 re f';
drawText($ops, 'F2', 16, 54, 786, "ERP Vendas - Pedido de Venda #{$orderId}", '1 1 1');
drawText($ops, 'F1', 8.5, 54, 767, "Emitido em {$generatedAt} por {$currentUser['username']} ({$currentUser['role']})", '0.80 0.85 0.90');

// Badge de status
$ops[] = sprintf('%s rg 402 770 138 24 re f', $badgeBg);
drawText($ops, 'F2', 8, $badgeX, 779, $status, $badgeText);

// Metadados
$ops[] = '0.7 w 0.97 0.98 0.99 rg 0.80 0.84 0.88 RG 40 676 515 56 re B';
drawText($ops, 'F2', 9, 54, 711, 'Pedido Nº:');
drawText($ops, 'F1', 9, 114, 711, "#{$orderId}", '0.20 0.25 0.33');
drawText($ops, 'F2', 9, 286, 711, 'Criado em:');
drawText($ops, 'F1', 9, 348, 711, $createdAt, '0.20 0.25 0.33');

drawText($ops, 'F2', 9, 54, 691, 'Status:');
drawText($ops, 'F1', 9, 114, 691, $status, '0.20 0.25 0.33');
drawText($ops, 'F2', 9, 286, 691, 'Emitido por:');
drawText($ops, 'F1', 9, 348, 691, "{$currentUser['name']} ({$currentUser['role']})", '0.20 0.25 0.33');

// Itens
drawText($ops, 'F2', 11, 40, 644, 'Itens do Pedido');
$ops[] = '0.12 0.16 0.23 rg 40 614 515 22 re f';
drawText($ops, 'F2', 8.5, 50, 622, 'Produto', '1 1 1');
drawText($ops, 'F2', 8.5, 276, 622, 'Qtd', '1 1 1');
drawText($ops, 'F2', 8.5, 314, 622, 'Preço Unit.', '1 1 1');
drawText($ops, 'F2', 8.5, 396, 622, 'Desconto', '1 1 1');
drawText($ops, 'F2', 8.5, 458, 622, 'Total Líquido', '1 1 1');

$ops[] = '0.7 w 0.80 0.84 0.88 RG 40 582 515 32 re S';
drawText($ops, 'F1', 9, 50, 595, $productName, '0.10 0.14 0.20');
drawText($ops, 'F1', 9, 276, 595, (string)$qty, '0.10 0.14 0.20');
drawText($ops, 'F1', 9, 314, 595, formatBRL($unitPrice), '0.10 0.14 0.20');
drawText($ops, 'F1', 9, 396, 595, number_format($discountPct, 1, ',', '.') . '%', '0.10 0.14 0.20');
drawText($ops, 'F2', 9, 458, 595, formatBRL($netTotal), '0.06 0.09 0.16');

// Regras de negócio
drawText($ops, 'F2', 9, 40, 550, 'Regras de Alçada e Permissão:');
drawText($ops, 'F1', 8, 40, 536, '- 0% a 10%: aprovação automática.', '0.28 0.33 0.41');
drawText($ops, 'F1', 8, 40, 523, '- 10,01% a 30%: exige alçada de GERENTE.', '0.28 0.33 0.41');
drawText($ops, 'F1', 8, 40, 510, '- Acima de 30%: bloqueado no backend (HTTP 422).', '0.28 0.33 0.41');
drawText($ops, 'F1', 8, 40, 497, '- Alteração de pedido: exclusiva de GERENTE (HTTP 403).', '0.28 0.33 0.41');

// Totais
$ops[] = '0.7 w 0.97 0.98 0.99 rg 0.80 0.84 0.88 RG 310 494 245 72 re B';
drawText($ops, 'F1', 9, 324, 546, 'Total Bruto:', '0.20 0.25 0.33');
drawText($ops, 'F1', 9, 448, 546, formatBRL($grossTotal), '0.10 0.14 0.20');
drawText($ops, 'F1', 9, 324, 528, 'Desconto (' . number_format($discountPct, 1, ',', '.') . '%):', '0.20 0.25 0.33');
drawText($ops, 'F1', 9, 448, 528, '- ' . formatBRL($discountValue), '0.72 0.11 0.11');
$ops[] = '0.6 w 0.80 0.84 0.88 RG 324 519 m 541 519 l S';
drawText($ops, 'F2', 10, 324, 503, 'Total Líquido:', '0.06 0.09 0.16');
drawText($ops, 'F2', 10, 448, 503, formatBRL($netTotal), '0.06 0.09 0.16');

// Auditoria
drawText($ops, 'F2', 11, 40, 464, 'Histórico de Auditoria do Pedido');
$ops[] = '0.7 w 0.80 0.84 0.88 RG 40 458 m 555 458 l S';

$y = 440.0;
if (count($logs) === 0) {
    drawText($ops, 'F1', 8.5, 40, $y, 'Nenhum evento registrado para este pedido.', '0.45 0.50 0.57');
} else {
    $truncated = false;
    foreach ($logs as $log) {
        $entryText = '[' . formatDateBr((string)$log['created_at']) . '] ' . (string)$log['event_description'];
        $wrappedLines = wrapTextLines($entryText, 94);
        foreach ($wrappedLines as $line) {
            if ($y < 76.0) {
                $truncated = true;
                break 2;
            }
            drawText($ops, 'F1', 8, 40, $y, $line, '0.20 0.25 0.33');
            $y -= 12.0;
        }
        $y -= 4.0;
    }

    if ($truncated) {
        drawText($ops, 'F1', 7.5, 40, max(58.0, $y), '... (eventos adicionais omitidos para caber em 1 página)', '0.45 0.50 0.57');
    }
}

// Rodapé
$ops[] = '0.6 w 0.80 0.84 0.88 RG 40 48 m 555 48 l S';
drawText(
    $ops,
    'F1',
    7.5,
    40,
    34,
    "ERP Vendas - Regras de Negócio | Autenticado como {$currentUser['username']} ({$currentUser['role']}) | Pedido #{$orderId}",
    '0.45 0.50 0.57'
);

$stream = implode("\n", $ops);

$objects = [
    1 => '<< /Type /Catalog /Pages 2 0 R >>',
    2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
    3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>',
    4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
    5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
    6 => "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream",
];

$pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
$offsets = [0];

foreach ($objects as $num => $body) {
    $offsets[$num] = strlen($pdf);
    $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
}

$xrefOffset = strlen($pdf);
$totalObjs = count($objects) + 1;
$pdf .= "xref\n0 {$totalObjs}\n";
$pdf .= "0000000000 65535 f \n";
for ($i = 1; $i <= count($objects); $i++) {
    $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
}
$pdf .= "trailer\n<< /Size {$totalObjs} /Root 1 0 R >>\n";
$pdf .= "startxref\n{$xrefOffset}\n%%EOF\n";

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: application/pdf');
header("Content-Disposition: inline; filename=\"pedido-{$orderId}.pdf\"");
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
header('Content-Length: ' . strlen($pdf));
echo $pdf;
