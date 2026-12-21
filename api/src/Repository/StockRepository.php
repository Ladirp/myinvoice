<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Evidence dílů / materiálu v zásobě (stock_items + stock_issues).
 *
 * Čistě množstevní evidence: zbývá = quantity − SUM(použití). Žádné oceňování,
 * žádná vazba na účetnictví nebo DPH. Vše je scoped per tenant (supplier_id).
 */
final class StockRepository
{
    /** Tolerance pro porovnání DECIMAL(12,3) množství. */
    private const EPS = 0.0005;

    public function __construct(private readonly Connection $db) {}

    /**
     * @param array{q?:string, only_available?:bool, purchase_invoice_id?:int} $filters
     * @return list<array<string,mixed>>
     */
    public function list(int $supplierId, array $filters = []): array
    {
        $where = ['si.supplier_id = ?'];
        $params = [$supplierId];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(si.name LIKE ? OR si.code LIKE ? OR si.note LIKE ? OR pi.vendor_invoice_number LIKE ? OR v.company_name LIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($params, $like, $like, $like, $like, $like);
        }
        if (!empty($filters['purchase_invoice_id'])) {
            $where[] = 'si.purchase_invoice_id = ?';
            $params[] = (int) $filters['purchase_invoice_id'];
        }

        $sql = 'WITH used AS (
                    SELECT stock_item_id, SUM(quantity) AS used_qty, MAX(issued_on) AS last_issued_on
                      FROM stock_issues
                     WHERE supplier_id = ?
                     GROUP BY stock_item_id
                )
                SELECT si.*,
                       COALESCE(u.used_qty, 0) AS used_quantity,
                       si.quantity - COALESCE(u.used_qty, 0) AS remaining_quantity,
                       u.last_issued_on,
                       pi.vendor_invoice_number AS purchase_invoice_number,
                       pi.varsymbol AS purchase_invoice_varsymbol,
                       v.company_name AS vendor_name
                  FROM stock_items si
             LEFT JOIN used u ON u.stock_item_id = si.id
             LEFT JOIN purchase_invoices pi ON pi.id = si.purchase_invoice_id AND pi.supplier_id = si.supplier_id
             LEFT JOIN clients v ON v.id = pi.vendor_id
                 WHERE ' . implode(' AND ', $where);
        if (!empty($filters['only_available'])) {
            $sql .= ' AND si.quantity - COALESCE(u.used_qty, 0) > ' . self::EPS;
        }
        $sql .= ' ORDER BY si.received_on DESC, si.id DESC';

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$supplierId, ...$params]);
        return array_map(fn (array $r) => $this->castItem($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function find(int $id, int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT si.*,
                    (SELECT COALESCE(SUM(x.quantity), 0) FROM stock_issues x WHERE x.stock_item_id = si.id) AS used_quantity,
                    pi.vendor_invoice_number AS purchase_invoice_number,
                    pi.varsymbol AS purchase_invoice_varsymbol,
                    v.company_name AS vendor_name
               FROM stock_items si
          LEFT JOIN purchase_invoices pi ON pi.id = si.purchase_invoice_id AND pi.supplier_id = si.supplier_id
          LEFT JOIN clients v ON v.id = pi.vendor_id
              WHERE si.id = ? AND si.supplier_id = ?'
        );
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;
        $row['remaining_quantity'] = (float) $row['quantity'] - (float) $row['used_quantity'];
        $item = $this->castItem($row);
        $item['issues'] = $this->issuesFor($id, $supplierId);
        return $item;
    }

    /** @return list<array<string,mixed>> */
    public function issuesFor(int $stockItemId, int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT x.*, c.company_name AS client_name
               FROM stock_issues x
          LEFT JOIN clients c ON c.id = x.client_id
              WHERE x.stock_item_id = ? AND x.supplier_id = ?
              ORDER BY x.issued_on DESC, x.id DESC'
        );
        $stmt->execute([$stockItemId, $supplierId]);
        return array_map(fn (array $r) => $this->castIssue($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string,mixed> $data validovaná data (name, code, unit, quantity, …)
     */
    public function create(int $supplierId, array $data, ?int $userId): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO stock_items (supplier_id, purchase_invoice_id, source_order_index, code, name, unit,
                                      quantity, unit_price_without_vat, currency_code, received_on, note, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $supplierId,
            $data['purchase_invoice_id'] ?? null,
            $data['source_order_index'] ?? null,
            $data['code'] ?? null,
            $data['name'],
            $data['unit'],
            $data['quantity'],
            $data['unit_price_without_vat'] ?? null,
            $data['currency_code'] ?? null,
            $data['received_on'],
            $data['note'] ?? null,
            $userId,
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * Úprava karty dílu. Množství nesmí klesnout pod již použité.
     *
     * @return array{ok:bool, error?:string}
     */
    public function update(int $id, int $supplierId, array $data): array
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $used = $this->lockAndGetUsed($id, $supplierId);
            if ($used === null) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'not_found'];
            }
            if ((float) $data['quantity'] + self::EPS < $used) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'quantity_below_used'];
            }
            $pdo->prepare(
                'UPDATE stock_items
                    SET code = ?, name = ?, unit = ?, quantity = ?, unit_price_without_vat = ?,
                        received_on = ?, note = ?
                  WHERE id = ? AND supplier_id = ?'
            )->execute([
                $data['code'] ?? null, $data['name'], $data['unit'], $data['quantity'],
                $data['unit_price_without_vat'] ?? null, $data['received_on'], $data['note'] ?? null,
                $id, $supplierId,
            ]);
            $pdo->commit();
            return ['ok' => true];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Smazání karty. Díl s evidovaným použitím smazat nejde (nejdřív je potřeba
     * smazat použití), aby nezmizela historie.
     *
     * @return array{deleted:bool, blocked?:bool, issues_count?:int}
     */
    public function delete(int $id, int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM stock_issues WHERE stock_item_id = ? AND supplier_id = ?');
        $stmt->execute([$id, $supplierId]);
        $count = (int) $stmt->fetchColumn();
        if ($count > 0) {
            return ['deleted' => false, 'blocked' => true, 'issues_count' => $count];
        }
        $del = $this->db->pdo()->prepare('DELETE FROM stock_items WHERE id = ? AND supplier_id = ?');
        $del->execute([$id, $supplierId]);
        return ['deleted' => $del->rowCount() > 0];
    }

    /**
     * Zapíše použití dílu. Hlídá, aby se nepoužilo víc, než zbývá (řádkový zámek
     * na kartě, takže dvě souběžná použití nepřečerpají zásobu).
     *
     * @return array{ok:bool, id?:int, error?:string, remaining?:float}
     */
    public function addIssue(int $stockItemId, int $supplierId, array $data, ?int $userId): array
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $used = $this->lockAndGetUsed($stockItemId, $supplierId);
            if ($used === null) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'not_found'];
            }
            $qtyStmt = $pdo->prepare('SELECT quantity FROM stock_items WHERE id = ?');
            $qtyStmt->execute([$stockItemId]);
            $remaining = (float) $qtyStmt->fetchColumn() - $used;
            if ((float) $data['quantity'] > $remaining + self::EPS) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'insufficient_quantity', 'remaining' => round($remaining, 3)];
            }
            $pdo->prepare(
                'INSERT INTO stock_issues (supplier_id, stock_item_id, quantity, issued_on, client_id, note, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $supplierId, $stockItemId, $data['quantity'], $data['issued_on'],
                $data['client_id'] ?? null, $data['note'] ?? null, $userId,
            ]);
            $id = (int) $pdo->lastInsertId();
            $pdo->commit();
            return ['ok' => true, 'id' => $id];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function deleteIssue(int $issueId, int $stockItemId, int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'DELETE FROM stock_issues WHERE id = ? AND stock_item_id = ? AND supplier_id = ?'
        );
        $stmt->execute([$issueId, $stockItemId, $supplierId]);
        return $stmt->rowCount() > 0;
    }

    /** Patří klient (zákazník) tenantovi? */
    public function clientBelongsTo(int $clientId, int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM clients WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$clientId, $supplierId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Položky přijaté faktury s informací, kolik z nich už je v zásobě.
     *
     * @return array{invoice:array<string,mixed>, lines:list<array<string,mixed>>}|null
     */
    public function purchaseInvoiceLines(int $purchaseInvoiceId, int $supplierId): ?array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT pi.id, pi.vendor_invoice_number, pi.varsymbol, pi.issue_date, pi.received_at,
                    pi.prices_include_vat, cur.code AS currency
               FROM purchase_invoices pi
               JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.id = ? AND pi.supplier_id = ?'
        );
        $stmt->execute([$purchaseInvoiceId, $supplierId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($invoice === false) return null;

        $stmt = $pdo->prepare(
            'WITH stocked AS (
                SELECT source_order_index, SUM(quantity) AS qty
                  FROM stock_items
                 WHERE purchase_invoice_id = ? AND supplier_id = ? AND source_order_index IS NOT NULL
                 GROUP BY source_order_index
             )
             SELECT it.order_index, it.description, it.quantity, it.unit,
                    it.unit_price_without_vat, it.total_without_vat,
                    COALESCE(s.qty, 0) AS stocked_quantity
               FROM purchase_invoice_items it
          LEFT JOIN stocked s ON s.source_order_index = it.order_index
              WHERE it.purchase_invoice_id = ?
              ORDER BY it.order_index, it.id'
        );
        $stmt->execute([$purchaseInvoiceId, $supplierId, $purchaseInvoiceId]);
        $lines = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $qty = (float) $r['quantity'];
            // V režimu „ceny s DPH" nese unit_price_without_vat brutto — netto dopočteme z řádkového základu.
            $unitNet = !empty($invoice['prices_include_vat']) && $qty != 0.0
                ? round((float) $r['total_without_vat'] / $qty, 2)
                : (float) $r['unit_price_without_vat'];
            $lines[] = [
                'order_index'            => (int) $r['order_index'],
                'description'            => (string) $r['description'],
                'quantity'               => $qty,
                'unit'                   => (string) $r['unit'],
                'unit_price_without_vat' => $unitNet,
                'stocked_quantity'       => (float) $r['stocked_quantity'],
            ];
        }

        return [
            'invoice' => [
                'id'                    => (int) $invoice['id'],
                'vendor_invoice_number' => $invoice['vendor_invoice_number'],
                'varsymbol'             => $invoice['varsymbol'],
                'issue_date'            => $invoice['issue_date'],
                'received_at'           => $invoice['received_at'],
                'currency'              => $invoice['currency'],
            ],
            'lines' => $lines,
        ];
    }

    /**
     * Naskladní vybrané položky přijaté faktury. Množství nesmí přesáhnout to,
     * co z dané položky ještě v zásobě není.
     *
     * @param list<array{order_index:int, quantity:float, code:?string, name:?string}> $lines
     * @return array{ok:bool, ids?:list<int>, error?:string, order_index?:int}
     */
    public function stockFromPurchaseInvoice(int $purchaseInvoiceId, int $supplierId, array $lines, ?string $receivedOn, ?int $userId): array
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            // Zámek hlavičky faktury serializuje souběžné naskladnění téže faktury.
            $lock = $pdo->prepare('SELECT id FROM purchase_invoices WHERE id = ? AND supplier_id = ? FOR UPDATE');
            $lock->execute([$purchaseInvoiceId, $supplierId]);
            if ($lock->fetchColumn() === false) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'not_found'];
            }
            $data = $this->purchaseInvoiceLines($purchaseInvoiceId, $supplierId);
            if ($data === null) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'not_found'];
            }
            $byIndex = [];
            foreach ($data['lines'] as $l) $byIndex[$l['order_index']] = $l;

            $ids = [];
            foreach ($lines as $line) {
                $src = $byIndex[$line['order_index']] ?? null;
                if ($src === null) {
                    $pdo->rollBack();
                    return ['ok' => false, 'error' => 'line_not_found', 'order_index' => $line['order_index']];
                }
                $available = $src['quantity'] - $src['stocked_quantity'];
                if ($line['quantity'] > $available + self::EPS) {
                    $pdo->rollBack();
                    return ['ok' => false, 'error' => 'over_invoice_quantity', 'order_index' => $line['order_index']];
                }
                $name = $line['name'] ?? mb_substr(trim(preg_replace('/\s+/u', ' ', $src['description']) ?? ''), 0, 255);
                $ids[] = $this->create($supplierId, [
                    'purchase_invoice_id'    => $purchaseInvoiceId,
                    'source_order_index'     => $line['order_index'],
                    'code'                   => $line['code'],
                    'name'                   => $name !== '' ? $name : '—',
                    'unit'                   => $src['unit'] !== '' ? mb_substr($src['unit'], 0, 20) : 'ks',
                    'quantity'               => $line['quantity'],
                    'unit_price_without_vat' => $src['unit_price_without_vat'],
                    'currency_code'          => $data['invoice']['currency'],
                    'received_on'            => $receivedOn ?? ($data['invoice']['received_at'] ?: $data['invoice']['issue_date']),
                    'note'                   => null,
                ], $userId);
            }
            $pdo->commit();
            return ['ok' => true, 'ids' => $ids];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Zamkne kartu (FOR UPDATE) a vrátí již použité množství; null = karta neexistuje.
     * Musí běžet uvnitř transakce.
     */
    private function lockAndGetUsed(int $id, int $supplierId): ?float
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT id FROM stock_items WHERE id = ? AND supplier_id = ? FOR UPDATE');
        $stmt->execute([$id, $supplierId]);
        if ($stmt->fetchColumn() === false) return null;
        $stmt = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0) FROM stock_issues WHERE stock_item_id = ?');
        $stmt->execute([$id]);
        return (float) $stmt->fetchColumn();
    }

    private function castItem(array $r): array
    {
        return [
            'id'                         => (int) $r['id'],
            'purchase_invoice_id'        => $r['purchase_invoice_id'] !== null ? (int) $r['purchase_invoice_id'] : null,
            'source_order_index'         => $r['source_order_index'] !== null ? (int) $r['source_order_index'] : null,
            'purchase_invoice_number'    => $r['purchase_invoice_number'] ?? null,
            'purchase_invoice_varsymbol' => $r['purchase_invoice_varsymbol'] ?? null,
            'vendor_name'                => $r['vendor_name'] ?? null,
            'code'                       => $r['code'],
            'name'                       => $r['name'],
            'unit'                       => $r['unit'],
            'quantity'                   => round((float) $r['quantity'], 3),
            'used_quantity'              => round((float) ($r['used_quantity'] ?? 0), 3),
            'remaining_quantity'         => round((float) ($r['remaining_quantity'] ?? 0), 3),
            'unit_price_without_vat'     => $r['unit_price_without_vat'] !== null ? (float) $r['unit_price_without_vat'] : null,
            'currency_code'              => $r['currency_code'],
            'received_on'                => $r['received_on'],
            'last_issued_on'             => $r['last_issued_on'] ?? null,
            'note'                       => $r['note'],
            'created_at'                 => $r['created_at'],
        ];
    }

    private function castIssue(array $r): array
    {
        return [
            'id'            => (int) $r['id'],
            'stock_item_id' => (int) $r['stock_item_id'],
            'quantity'      => round((float) $r['quantity'], 3),
            'issued_on'     => $r['issued_on'],
            'client_id'     => $r['client_id'] !== null ? (int) $r['client_id'] : null,
            'client_name'   => $r['client_name'] ?? null,
            'note'          => $r['note'],
            'created_at'    => $r['created_at'],
        ];
    }
}
