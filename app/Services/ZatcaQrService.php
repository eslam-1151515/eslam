<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Tenant;
use Carbon\CarbonInterface;

class ZatcaQrService
{
    /**
     * Generate ZATCA Phase 1 TLV Base64 QR payload.
     */
    public function generate(
        string $sellerName,
        string $vatNumber,
        string|CarbonInterface $timestamp,
        float|string $totalWithVat,
        float|string $vatAmount
    ): string {
        $isoTimestamp = $timestamp instanceof CarbonInterface
            ? $timestamp->toIso8601String()
            : (string) $timestamp;

        $formattedTotal = is_numeric($totalWithVat)
            ? number_format((float) $totalWithVat, 2, '.', '')
            : (string) $totalWithVat;

        $formattedVat = is_numeric($vatAmount)
            ? number_format((float) $vatAmount, 2, '.', '')
            : (string) $vatAmount;

        $tlv = $this->encodeTlv(1, $sellerName)
            . $this->encodeTlv(2, $vatNumber)
            . $this->encodeTlv(3, $isoTimestamp)
            . $this->encodeTlv(4, $formattedTotal)
            . $this->encodeTlv(5, $formattedVat);

        return base64_encode($tlv);
    }

    /**
     * Generate ZATCA TLV Base64 QR payload directly from an Order (and optional Tenant).
     */
    public function generateForOrder(Order $order, ?Tenant $tenant = null): string
    {
        $tenant = $tenant ?? ($order->tenant_id ? Tenant::find($order->tenant_id) : null);

        $sellerName = $tenant?->name ?: config('app.name', 'OrderSaif Store');
        $vatNumber = (string) ($tenant?->vat_number ?? '');
        $timestamp = $order->created_at ? $order->created_at->toIso8601String() : now()->toIso8601String();
        $totalWithVat = (float) ($order->total ?? 0);
        $vatAmount = (float) ($order->vat_amount ?? 0);

        return $this->generate($sellerName, $vatNumber, $timestamp, $totalWithVat, $vatAmount);
    }

    /**
     * Encode a single Tag-Length-Value binary segment.
     */
    protected function encodeTlv(int $tag, string $value): string
    {
        // ZATCA Phase 1 uses 1-byte length (max 255 bytes UTF-8)
        $bytes = mb_strcut($value, 0, 255, 'UTF-8');
        $length = strlen($bytes);

        return chr($tag) . chr($length) . $bytes;
    }

    /**
     * Decode a ZATCA Base64 TLV string back into an associative array keyed by tag (1..5).
     *
     * @return array<int, string>
     */
    public function decode(string $base64Tlv): array
    {
        $binary = base64_decode($base64Tlv, true);
        if ($binary === false) {
            return [];
        }

        $result = [];
        $offset = 0;
        $totalLen = strlen($binary);

        while ($offset + 2 <= $totalLen) {
            $tag = ord($binary[$offset]);
            $length = ord($binary[$offset + 1]);
            $offset += 2;

            if ($offset + $length > $totalLen) {
                break;
            }

            $result[$tag] = substr($binary, $offset, $length);
            $offset += $length;
        }

        return $result;
    }
}
