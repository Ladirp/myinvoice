<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

/**
 * Validace a normalizace vstupů evidence dílů (karta dílu, použití, naskladnění
 * z přijaté faktury). Čisté funkce bez DB — chyba = \InvalidArgumentException
 * s českou hláškou pro uživatele.
 */
final class StockInput
{
    private const MAX_QTY = 999999999.999;

    /**
     * @return array{code:?string, name:string, unit:string, quantity:float, unit_price_without_vat:?float,
     *               currency_code:?string, received_on:string, note:?string}
     */
    public static function item(array $body): array
    {
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '') throw new \InvalidArgumentException('Název dílu je povinný.');
        if (mb_strlen($name) > 255) throw new \InvalidArgumentException('Název dílu je příliš dlouhý (max 255 znaků).');

        $code = self::optionalString($body['code'] ?? null, 50, 'Kód dílu');
        $unit = trim((string) ($body['unit'] ?? ''));
        if ($unit === '') $unit = 'ks';
        if (mb_strlen($unit) > 20) throw new \InvalidArgumentException('Jednotka je příliš dlouhá (max 20 znaků).');

        $quantity = self::quantity($body['quantity'] ?? null, 'Množství');

        $price = null;
        if (isset($body['unit_price_without_vat']) && $body['unit_price_without_vat'] !== '') {
            if (!is_numeric($body['unit_price_without_vat'])) {
                throw new \InvalidArgumentException('Cena musí být číslo.');
            }
            $price = round((float) $body['unit_price_without_vat'], 2);
            if (abs($price) > 9999999999.99) throw new \InvalidArgumentException('Cena je mimo povolený rozsah.');
        }

        $currency = null;
        if (isset($body['currency_code']) && $body['currency_code'] !== '' && $body['currency_code'] !== null) {
            $currency = strtoupper(trim((string) $body['currency_code']));
            if (!preg_match('/^[A-Z]{3}$/', $currency)) throw new \InvalidArgumentException('Neplatný kód měny.');
        }

        return [
            'code'                   => $code,
            'name'                   => $name,
            'unit'                   => $unit,
            'quantity'               => $quantity,
            'unit_price_without_vat' => $price,
            'currency_code'          => $currency,
            'received_on'            => self::date($body['received_on'] ?? null, 'Datum nákupu'),
            'note'                   => self::optionalString($body['note'] ?? null, 500, 'Poznámka'),
        ];
    }

    /**
     * @return array{quantity:float, issued_on:string, client_id:?int, note:?string}
     */
    public static function issue(array $body): array
    {
        $clientId = null;
        if (isset($body['client_id']) && $body['client_id'] !== '' && $body['client_id'] !== null) {
            if (!ctype_digit((string) $body['client_id']) || (int) $body['client_id'] <= 0) {
                throw new \InvalidArgumentException('Neplatný zákazník.');
            }
            $clientId = (int) $body['client_id'];
        }
        return [
            'quantity'  => self::quantity($body['quantity'] ?? null, 'Použité množství'),
            'issued_on' => self::date($body['issued_on'] ?? null, 'Datum použití'),
            'client_id' => $clientId,
            'note'      => self::optionalString($body['note'] ?? null, 500, 'Poznámka'),
        ];
    }

    /**
     * Řádky k naskladnění z přijaté faktury: [{order_index, quantity, code?, name?}].
     *
     * @return list<array{order_index:int, quantity:float, code:?string, name:?string}>
     */
    public static function purchaseLines(array $body): array
    {
        $lines = $body['lines'] ?? null;
        if (!is_array($lines) || $lines === []) {
            throw new \InvalidArgumentException('Vyberte alespoň jednu položku k naskladnění.');
        }
        $out = [];
        $seen = [];
        foreach ($lines as $line) {
            if (!is_array($line) || !isset($line['order_index']) || !is_numeric($line['order_index'])) {
                throw new \InvalidArgumentException('Neplatná položka faktury.');
            }
            $idx = (int) $line['order_index'];
            if (isset($seen[$idx])) throw new \InvalidArgumentException('Položka faktury je ve výběru dvakrát.');
            $seen[$idx] = true;
            $name = isset($line['name']) ? trim((string) $line['name']) : '';
            if (mb_strlen($name) > 255) throw new \InvalidArgumentException('Název dílu je příliš dlouhý (max 255 znaků).');
            $out[] = [
                'order_index' => $idx,
                'quantity'    => self::quantity($line['quantity'] ?? null, 'Množství'),
                'code'        => self::optionalString($line['code'] ?? null, 50, 'Kód dílu'),
                'name'        => $name !== '' ? $name : null,
            ];
        }
        return $out;
    }

    private static function quantity(mixed $raw, string $label): float
    {
        if ($raw === null || $raw === '' || !is_numeric($raw)) {
            throw new \InvalidArgumentException($label . ' musí být číslo.');
        }
        $q = round((float) $raw, 3);
        if ($q <= 0) throw new \InvalidArgumentException($label . ' musí být větší než nula.');
        if ($q > self::MAX_QTY) throw new \InvalidArgumentException($label . ' je mimo povolený rozsah.');
        return $q;
    }

    private static function date(mixed $raw, string $label): string
    {
        $s = trim((string) ($raw ?? ''));
        if ($s === '') return (new \DateTimeImmutable('today'))->format('Y-m-d');
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $s);
        if ($d === false || $d->format('Y-m-d') !== $s) {
            throw new \InvalidArgumentException($label . ' není platné datum (RRRR-MM-DD).');
        }
        return $s;
    }

    private static function optionalString(mixed $raw, int $max, string $label): ?string
    {
        if ($raw === null) return null;
        $s = trim((string) $raw);
        if ($s === '') return null;
        if (mb_strlen($s) > $max) throw new \InvalidArgumentException($label . ': text je příliš dlouhý (max ' . $max . ' znaků).');
        return $s;
    }
}
