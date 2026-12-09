<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class AlfalahQrClient
{
    public function assertConfigured(): void
    {
        foreach (['user_id', 'password', 'hash_key', 'bank_company_id', 'product_id', 'merchant_id', 'terminal_id'] as $key) {
            if (trim((string) config('alfalah_qr.'.$key)) === '') {
                throw ValidationException::withMessages(['qr' => 'QR payments are not configured. Please contact your administrator.']);
            }
        }
        if (!in_array(config('alfalah_qr.environment'), ['sandbox', 'production'], true)) {
            throw new \LogicException('Invalid QR environment.');
        }
    }

    public function generatePayload(string $transaction, string $order, string $amount): array
    {
        $data = [
            'UserId' => (string) config('alfalah_qr.user_id'),
            'Password' => (string) config('alfalah_qr.password'),
            'TransactionId' => $transaction,
            'CompanyId' => (string) config('alfalah_qr.bank_company_id'),
            'ProductId' => (string) config('alfalah_qr.product_id'),
            'OrderId' => $order, 'Amount' => $amount,
            'MerchantPAN' => (string) config('alfalah_qr.merchant_pan'), 'Reserved' => '',
        ];
        $data['DataHash'] = $this->hash(implode('+', array_slice($data, 0, 8)));
        $data['MerchantId'] = (string) config('alfalah_qr.merchant_id');
        $data['TerminalId'] = (string) config('alfalah_qr.terminal_id');
        $data['Scheme'] = (string) config('alfalah_qr.scheme');
        return $data;
    }

    public function notificationPayload(string $order, string $date): array
    {
        $data = [
            'UserId' => (string) config('alfalah_qr.user_id'),
            'Password' => (string) config('alfalah_qr.password'),
            'MerchantID' => (string) config('alfalah_qr.merchant_id'),
            'TerminalID' => (string) config('alfalah_qr.terminal_id'),
            'OrderID' => $order, 'TransactionDate' => $date,
        ];
        // Verified against the PDF's notification request/hash: literal '+' separators.
        $data['DataHash'] = $this->hash(implode('+', $data));
        return $data;
    }

    private function hash(string $value): string
    {
        // The bank's .NET example uses ASCII, HMAC-SHA256 and lower-case hex.
        if (preg_match('/[^\x00-\x7F]/', $value.(string) config('alfalah_qr.hash_key'))) {
            throw new \LogicException('Bank QR signing fields must be ASCII.');
        }
        return hash_hmac('sha256', $value, (string) config('alfalah_qr.hash_key'));
    }

    public function generate(string $transaction, string $order, string $amount): array
    {
        return $this->post('GenerateQRString', $this->generatePayload($transaction, $order, $amount));
    }

    public function status(string $order, string $date): array
    {
        return $this->post('SendPOSNotification', $this->notificationPayload($order, $date));
    }

    private function post(string $path, array $data): array
    {
        $this->assertConfigured();
        $base = config('alfalah_qr.environment') === 'production'
            ? 'https://payments.bankalfalah.com/FintechApis/QR/'
            : 'https://mvisa.bankalfalah.com/SendNotificationCenter/QR/';
        // No automatic retries for generation: a timeout is an UNKNOWN outcome.
        $response = Http::acceptJson()->asJson()->timeout(25)
            ->withOptions(['connect_timeout' => 10, 'allow_redirects' => false])->post($base.$path, $data);
        if (!$response->successful() || !is_array($response->json())) {
            throw new \RuntimeException('Bank QR service is temporarily unavailable.');
        }
        return $response->json();
    }
}
