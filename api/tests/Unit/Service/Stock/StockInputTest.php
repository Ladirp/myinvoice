<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Stock;

use MyInvoice\Service\Stock\StockInput;
use PHPUnit\Framework\TestCase;

final class StockInputTest extends TestCase
{
    public function testItemIsNormalized(): void
    {
        $item = StockInput::item([
            'name' => '  Zapalovací elektroda ',
            'code' => '',
            'quantity' => '2.5',
            'unit_price_without_vat' => '199.999',
            'currency_code' => 'czk',
            'received_on' => '2026-12-01',
        ]);

        self::assertSame('Zapalovací elektroda', $item['name']);
        self::assertNull($item['code']);
        self::assertSame('ks', $item['unit']);
        self::assertSame(2.5, $item['quantity']);
        self::assertSame(200.0, $item['unit_price_without_vat']);
        self::assertSame('CZK', $item['currency_code']);
        self::assertSame('2026-12-01', $item['received_on']);
    }

    public function testItemDefaultsDateToToday(): void
    {
        $item = StockInput::item(['name' => 'Těsnění', 'quantity' => 1]);
        self::assertSame((new \DateTimeImmutable('today'))->format('Y-m-d'), $item['received_on']);
    }

    /** @return iterable<string, array{array<string,mixed>}> */
    public static function invalidItems(): iterable
    {
        yield 'missing name' => [['quantity' => 1]];
        yield 'zero quantity' => [['name' => 'x', 'quantity' => 0]];
        yield 'negative quantity' => [['name' => 'x', 'quantity' => -1]];
        yield 'text quantity' => [['name' => 'x', 'quantity' => 'abc']];
        yield 'invalid date' => [['name' => 'x', 'quantity' => 1, 'received_on' => '2026-02-30']];
        yield 'invalid currency' => [['name' => 'x', 'quantity' => 1, 'currency_code' => 'KORUNA']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidItems')]
    public function testInvalidItemIsRejected(array $body): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StockInput::item($body);
    }

    public function testIssueWithClient(): void
    {
        $issue = StockInput::issue(['quantity' => '1', 'issued_on' => '2026-12-10', 'client_id' => '42', 'note' => ' Kotel ']);
        self::assertSame(1.0, $issue['quantity']);
        self::assertSame(42, $issue['client_id']);
        self::assertSame('Kotel', $issue['note']);
    }

    public function testIssueRejectsInvalidClient(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StockInput::issue(['quantity' => 1, 'client_id' => 'abc']);
    }

    public function testPurchaseLinesRejectDuplicates(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StockInput::purchaseLines(['lines' => [
            ['order_index' => 0, 'quantity' => 1],
            ['order_index' => 0, 'quantity' => 2],
        ]]);
    }

    public function testPurchaseLinesRequireSelection(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StockInput::purchaseLines(['lines' => []]);
    }

    public function testPurchaseLinesAreNormalized(): void
    {
        $lines = StockInput::purchaseLines(['lines' => [['order_index' => '1', 'quantity' => '3', 'name' => ' Ventilátor ']]]);
        self::assertSame([['order_index' => 1, 'quantity' => 3.0, 'code' => null, 'name' => 'Ventilátor']], $lines);
    }
}
