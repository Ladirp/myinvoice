<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\StockRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Stock\StockInput;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Evidence dílů v zásobě:
 *   GET    /api/stock                               — seznam (?q=, ?only_available=1)
 *   GET    /api/stock/export                        — CSV export (stejné filtry)
 *   POST   /api/stock                               — ruční založení dílu
 *   GET    /api/stock/{id}                          — detail vč. historie použití
 *   PUT    /api/stock/{id}                          — úprava
 *   DELETE /api/stock/{id}                          — smazání (jen bez použití)
 *   POST   /api/stock/{id}/issues                   — použití dílu
 *   DELETE /api/stock/{id}/issues/{issueId}         — zrušení použití
 *   GET    /api/stock/purchase-invoices/{id}        — položky přijaté faktury + co je v zásobě
 *   POST   /api/stock/purchase-invoices/{id}        — naskladnění vybraných položek
 *
 * RBAC řeší RoleMiddleware (readonly GET, accountant+ mutace).
 */
final class StockAction
{
    public function __construct(
        private readonly StockRepository $repo,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        return Json::ok($response, $this->repo->list($supplierId, $this->filters($request)));
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $item = $this->repo->find((int) ($args['id'] ?? 0), $supplierId);
        if ($item === null) return Json::error($response, 'not_found', 'Díl nenalezen.', 404);
        return Json::ok($response, $item);
    }

    public function create(Request $request, Response $response): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        try {
            $data = StockInput::item((array) ($request->getParsedBody() ?? []));
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 400);
        }
        $id = $this->repo->create($supplierId, $data, $this->userId($request));
        $this->log($request, 'stock.item_created', $id, $data);
        return Json::ok($response, $this->repo->find($id, $supplierId), 201);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $id = (int) ($args['id'] ?? 0);
        $existing = $this->repo->find($id, $supplierId);
        if ($existing === null) return Json::error($response, 'not_found', 'Díl nenalezen.', 404);
        $body = (array) ($request->getParsedBody() ?? []);
        try {
            $data = StockInput::item($body);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 400);
        }
        $result = $this->repo->update($id, $supplierId, $data);
        if (!$result['ok']) {
            return ($result['error'] ?? '') === 'quantity_below_used'
                ? Json::error($response, 'quantity_below_used',
                    'Množství nemůže být menší než již použité (' . $this->fmt($existing['used_quantity']) . ' ' . $existing['unit'] . ').', 409)
                : Json::error($response, 'not_found', 'Díl nenalezen.', 404);
        }
        $this->log($request, 'stock.item_updated', $id, $data);
        return Json::ok($response, $this->repo->find($id, $supplierId));
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $id = (int) ($args['id'] ?? 0);
        if ($this->repo->find($id, $supplierId) === null) {
            return Json::error($response, 'not_found', 'Díl nenalezen.', 404);
        }
        $result = $this->repo->delete($id, $supplierId);
        if (!empty($result['blocked'])) {
            return Json::error($response, 'stock_item_in_use',
                'Díl nelze smazat — má zapsaná použití (' . (int) $result['issues_count'] . '). Nejdřív je zrušte.', 409);
        }
        $this->log($request, 'stock.item_deleted', $id, $result);
        return Json::ok($response, $result);
    }

    public function addIssue(Request $request, Response $response, array $args): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $id = (int) ($args['id'] ?? 0);
        try {
            $data = StockInput::issue((array) ($request->getParsedBody() ?? []));
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 400);
        }
        if ($data['client_id'] !== null && !$this->repo->clientBelongsTo($data['client_id'], $supplierId)) {
            return Json::error($response, 'validation_failed', 'Zákazník nenalezen.', 400);
        }
        $result = $this->repo->addIssue($id, $supplierId, $data, $this->userId($request));
        if (!$result['ok']) {
            if (($result['error'] ?? '') === 'insufficient_quantity') {
                return Json::error($response, 'insufficient_quantity',
                    'V zásobě zbývá jen ' . $this->fmt((float) $result['remaining']) . '.', 409,
                    ['remaining' => $result['remaining']]);
            }
            return Json::error($response, 'not_found', 'Díl nenalezen.', 404);
        }
        $this->log($request, 'stock.issue_created', $id, $data + ['issue_id' => $result['id']]);
        return Json::ok($response, $this->repo->find($id, $supplierId), 201);
    }

    public function deleteIssue(Request $request, Response $response, array $args): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $id = (int) ($args['id'] ?? 0);
        $issueId = (int) ($args['issueId'] ?? 0);
        if (!$this->repo->deleteIssue($issueId, $id, $supplierId)) {
            return Json::error($response, 'not_found', 'Použití nenalezeno.', 404);
        }
        $this->log($request, 'stock.issue_deleted', $id, ['issue_id' => $issueId]);
        return Json::ok($response, $this->repo->find($id, $supplierId));
    }

    public function purchaseInvoiceLines(Request $request, Response $response, array $args): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $piId = (int) ($args['id'] ?? 0);
        $data = $this->repo->purchaseInvoiceLines($piId, $supplierId);
        if ($data === null) return Json::error($response, 'not_found', 'Přijatá faktura nenalezena.', 404);
        $data['stock_items'] = $this->repo->list($supplierId, ['purchase_invoice_id' => $piId]);
        return Json::ok($response, $data);
    }

    public function stockFromPurchaseInvoice(Request $request, Response $response, array $args): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $piId = (int) ($args['id'] ?? 0);
        $body = (array) ($request->getParsedBody() ?? []);
        try {
            $lines = StockInput::purchaseLines($body);
            $receivedOn = null;
            if (!empty($body['received_on'])) {
                $receivedOn = StockInput::issue(['quantity' => 1, 'issued_on' => $body['received_on']])['issued_on'];
            }
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 400);
        }

        $result = $this->repo->stockFromPurchaseInvoice($piId, $supplierId, $lines, $receivedOn, $this->userId($request));
        if (!$result['ok']) {
            return match ($result['error'] ?? '') {
                'over_invoice_quantity' => Json::error($response, 'over_invoice_quantity',
                    'U položky č. ' . ((int) $result['order_index'] + 1) . ' je množství vyšší, než kolik na faktuře zbývá naskladnit.', 409),
                'line_not_found' => Json::error($response, 'validation_failed', 'Položka faktury nenalezena.', 400),
                default => Json::error($response, 'not_found', 'Přijatá faktura nenalezena.', 404),
            };
        }
        $this->log($request, 'stock.received_from_purchase', $piId, ['stock_item_ids' => $result['ids']], 'purchase_invoice');

        $data = $this->repo->purchaseInvoiceLines($piId, $supplierId) ?? [];
        $data['stock_items'] = $this->repo->list($supplierId, ['purchase_invoice_id' => $piId]);
        return Json::ok($response, $data, 201);
    }

    public function export(Request $request, Response $response): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $rows = $this->repo->list($supplierId, $this->filters($request));

        $fh = fopen('php://temp', 'w+');
        // BOM, aby Excel správně načetl UTF-8; středník = výchozí oddělovač českého Excelu.
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, ['Kód', 'Název', 'Jednotka', 'Nakoupeno', 'Použito', 'Zbývá', 'Cena/j bez DPH', 'Měna',
            'Datum nákupu', 'Faktura dodavatele', 'Dodavatel', 'Poslední použití', 'Poznámka'], ';', '"', '');
        foreach ($rows as $r) {
            fputcsv($fh, [
                $r['code'] ?? '', $r['name'], $r['unit'],
                $this->fmt($r['quantity']), $this->fmt($r['used_quantity']), $this->fmt($r['remaining_quantity']),
                $r['unit_price_without_vat'] !== null ? number_format($r['unit_price_without_vat'], 2, ',', '') : '',
                $r['currency_code'] ?? '', $r['received_on'], $r['purchase_invoice_number'] ?? '',
                $r['vendor_name'] ?? '', $r['last_issued_on'] ?? '', $r['note'] ?? '',
            ], ';', '"', '');
        }
        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        fclose($fh);

        $response->getBody()->write($csv);
        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="zasoba-dilu-' . date('Y-m-d') . '.csv"')
            ->withHeader('Content-Length', (string) strlen($csv))
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /** @return array{q:string, only_available:bool} */
    private function filters(Request $request): array
    {
        $q = $request->getQueryParams();
        return [
            'q'              => mb_substr(trim((string) ($q['q'] ?? '')), 0, 100),
            'only_available' => !empty($q['only_available']),
        ];
    }

    private function fmt(float $n): string
    {
        $s = rtrim(rtrim(number_format($n, 3, ',', ''), '0'), ',');
        return $s === '' || $s === '-0' ? '0' : $s;
    }

    private function userId(Request $request): ?int
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $id = (int) ($user['id'] ?? 0);
        return $id > 0 ? $id : null;
    }

    private function log(Request $request, string $action, int $id, array $payload, string $entity = 'stock_item'): void
    {
        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log($action, $this->userId($request), $entity, $id, $payload, $ip, $request->getHeaderLine('User-Agent'));
    }
}
