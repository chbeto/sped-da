<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use NFePHP\DA\NFe\Danfe;
use NFePHP\DA\CTe\Dacte;
use NFePHP\DA\CTe\DacteOS;
use NFePHP\DA\MDFe\Damdfe;
use NFePHP\DA\BPe\Dabpe;

header_remove('X-Powered-By');

function jsonError(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Identifica o tipo de documento fiscal a partir do elemento raiz do XML.
 * Funciona tanto para o XML "cru" (NFe, CTe, CTeOS, MDFe, BPe) quanto para
 * o envelope de processo/protocolo (nfeProc, cteProc, cteOSProc, mdfeProc,
 * bpeProc). Não usa busca por tags internas porque um CTe, por exemplo,
 * pode conter tags <infNFe> referenciando as notas fiscais transportadas.
 */
function detectarTipoDocumento(DOMDocument $dom): string
{
    $mapaRaizPorTipo = [
        'NFe' => 'nfe',
        'nfeProc' => 'nfe',
        'CTe' => 'cte',
        'cteProc' => 'cte',
        'CTeOS' => 'cteos',
        'cteOSProc' => 'cteos',
        'MDFe' => 'mdfe',
        'mdfeProc' => 'mdfe',
        'BPe' => 'bpe',
        'bpeProc' => 'bpe',
    ];

    $raiz = $dom->documentElement !== null
        ? ($dom->documentElement->localName ?? $dom->documentElement->nodeName)
        : '';

    return $mapaRaizPorTipo[$raiz] ?? '';
}

function gerarPdf(string $tipo, string $xml): string
{
    switch ($tipo) {
        case 'nfe':
            return (new Danfe($xml))->render();
        case 'cte':
            return (new Dacte($xml))->render();
        case 'cteos':
            return (new DacteOS($xml))->render();
        case 'mdfe':
            return (new Damdfe($xml))->render();
        case 'bpe':
            return (new Dabpe($xml))->render();
        default:
            throw new InvalidArgumentException(
                'Tipo de documento não suportado: "' . $tipo . '". ' .
                'Use nfe, cte, cteos, mdfe ou bpe.'
            );
    }
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = rtrim((string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'), '/');
if ($path === '') {
    $path = '/';
}

if ($method === 'GET' && $path === '/health') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'ok']);
    exit;
}

if ($method !== 'POST' || !in_array($path, ['/', '/pdf'], true)) {
    jsonError(404, 'Rota não encontrada. Envie um POST para /pdf com o XML no corpo da requisição.');
}

// Autenticação simples por API key (opcional, mas recomendada quando o
// serviço fica exposto para outra máquina, como o servidor do n8n).
$apiKey = (string) (getenv('API_KEY') ?: '');
if ($apiKey !== '') {
    $recebida = (string) ($_SERVER['HTTP_X_API_KEY'] ?? '');
    if ($recebida === '' || !hash_equals($apiKey, $recebida)) {
        jsonError(401, 'API key inválida ou ausente. Envie o cabeçalho "X-Api-Key".');
    }
}

// O XML pode chegar de 3 formas: corpo bruto (o mais comum vindo do n8n),
// um arquivo multipart/form-data no campo "file", ou um campo "xml" em
// um POST application/x-www-form-urlencoded.
if (!empty($_FILES['file']['tmp_name'])) {
    $xml = (string) file_get_contents($_FILES['file']['tmp_name']);
} elseif (!empty($_POST['xml'])) {
    $xml = (string) $_POST['xml'];
} else {
    $xml = (string) file_get_contents('php://input');
}

$xml = trim($xml);
if ($xml === '') {
    jsonError(
        400,
        'Nenhum XML foi recebido. Envie o XML no corpo da requisição, ' .
        'em um campo "xml" ou em um arquivo no campo "file".'
    );
}

libxml_use_internal_errors(true);
$dom = new DOMDocument();
if (!$dom->loadXML($xml)) {
    jsonError(400, 'XML inválido: não foi possível interpretar o documento enviado.');
}

$tipo = strtolower(trim((string) ($_GET['tipo'] ?? '')));
if ($tipo === '') {
    $tipo = detectarTipoDocumento($dom);
}

try {
    $pdf = gerarPdf($tipo, $xml);
} catch (InvalidArgumentException $e) {
    jsonError(422, $e->getMessage());
} catch (Throwable $e) {
    jsonError(500, 'Erro ao gerar o PDF: ' . $e->getMessage());
}

header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="documento.pdf"');
header('Content-Length: ' . (string) strlen($pdf));
echo $pdf;
