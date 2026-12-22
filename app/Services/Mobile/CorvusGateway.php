<?php

namespace App\Services\Mobile;

use App\Exceptions\MobileException;
use App\Exceptions\StockUnavailableException;
use App\Helpers\Country;
use App\Models\Back\Orders\Order;
use App\Models\CorvusPaymentAttempt;
use App\Models\Front\Checkout\Payment\Corvus;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class CorvusGateway
{
    private const FRAME_TEST_URL = 'https://wallet.test.corvuspay.com/api/js/1.0/init-payment';
    private const CPS_URL = [
        'test' => 'https://testcps.corvus.hr/status',
        'production' => 'https://cps.corvus.hr/status',
    ];

    public function available(): bool
    {
        $config = config('mobile_corvus.test');

        return config('mobile_corvus.enabled') === true && !app()->environment('production')
            && ctype_digit((string) $config['store_id']) && (int) $config['store_id'] > 0
            && !empty($config['secret']) && str_starts_with((string) $config['public_key'], 'PK_test_')
            && $this->hasCertificate($config);
    }

    private function hasCertificate(array $config): bool
    {
        return !empty($config['certificate']) && is_file($config['certificate']) && is_readable($config['certificate'])
            && (empty($config['private_key']) || (is_file($config['private_key']) && is_readable($config['private_key'])));
    }

    private function client(array $credentials): PendingRequest
    {
        $password = (string) $credentials['password'];
        $options = [
            'allow_redirects' => false,
            'verify' => true,
            'connect_timeout' => 3,
            'cert' => [$credentials['certificate'], $password],
        ];
        if (!empty($credentials['private_key'])) {
            $options['ssl_key'] = [$credentials['private_key'], $password];
        }

        return Http::withOptions($options)->timeout(8);
    }

    public function billingCountry(Order $order): string
    {
        $state = trim((string) $order->payment_state);
        $country = Country::list()->first(static function ($country) use ($state) {
            return $country['name'] === $state || $country['iso_code_2'] === strtoupper($state);
        });

        if (!$country || !$order->payment_fname || !$order->payment_lname || !$order->payment_email) {
            throw new MobileException('invalid_billing_address', 'Provjerite podatke za račun.', 422, 'Please check the billing details.');
        }

        return $country['iso_code_2'];
    }

    public function initialize(Order $order, CorvusPaymentAttempt $attempt): ?string
    {
        if (!$this->matchesStore($attempt) || !$this->available()) {
            return null;
        }

        $config = config('mobile_corvus.test');
        $amount = $attempt->amount_cents;
        $fields = [
            'version' => '1.6',
            'store_id' => $attempt->store_id,
            'order_number' => $attempt->order_number,
            'language' => $order->locale === 'en' ? 'en' : 'hr',
            'currency' => 'EUR',
            'amount' => sprintf('%d.%02d', intdiv($amount, 100), $amount % 100),
            'cart' => 'Biblos #' . $order->id,
            'require_complete' => false,
            'cardholder_name' => $order->payment_fname,
            'cardholder_surname' => $order->payment_lname,
            'cardholder_country_code' => $this->billingCountry($order),
            'cardholder_email' => $order->payment_email,
        ];
        $fields['signature'] = $this->signature($fields, $config['secret']);

        try {
            // No automatic retries. init-payment creates a new payment ID.
            $response = $this->client($config)->acceptJson()->post(self::FRAME_TEST_URL, $fields);
            $paymentId = $response->json('payment_id');
            if ($response->successful() && is_string($paymentId) && preg_match('/^[A-Za-z0-9._-]{1,255}$/D', $paymentId)) {
                return $paymentId;
            }
        } catch (Throwable $e) {
            // Never log a request, gateway response, or certificate exception.
        }

        return null;
    }

    public function validResult(CorvusPaymentAttempt $attempt, array $result): bool
    {
        $key = (string) config('mobile_corvus.test.secret');

        if (!$this->matchesStore($attempt) || $key === '' || !hash_equals((string) $attempt->payment_id, $result['paymentId'])) {
            return false;
        }

        // Failed SDK calls can be unsigned. They may request a status check,
        // but only the authenticated CPS response can change the order.
        if ($result['status'] === 'nok') {
            return true;
        }

        return $result['status'] === 'ok' && $result['approvalCode'] !== '' && $result['errorCode'] === ''
            && hash_equals($this->signature($result, $key), strtolower($result['signature']));
    }

    private function signature(array $fields, string $key): string
    {
        unset($fields['signature']);
        ksort($fields, SORT_STRING);
        $input = '';
        foreach ($fields as $name => $value) {
            $input .= $name . (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
        }

        return hash_hmac('sha256', $input, $key);
    }

    private function matchesStore(CorvusPaymentAttempt $attempt): bool
    {
        return $attempt->environment === 'test' && $attempt->store_id === (string) config('mobile_corvus.test.store_id');
    }

    public function canReconcileWeb(Order $order): bool
    {
        $merchant = (new Corvus($order))->statusMerchant();

        return $this->hasCertificate(config('mobile_corvus.web.' . $merchant['environment'], []));
    }

    // Called with the web order locked. An admin switching from one store
    // to another must not turn a successful transaction into "not found".
    public function bindWebReservation(Order $order): void
    {
        $credentials = (new Corvus($order))->statusMerchant();
        $merchant = $credentials['environment'] . ':' . $credentials['shop_id'];
        $rows = DB::table('checkout_reservations')->where('order_id', $order->id);
        $bound = $rows->lockForUpdate()->value('web_merchant');
        if ($bound !== null && $bound !== $merchant) {
            throw new StockUnavailableException(__('front.checkout.stock_error'));
        }

        if ($bound === null) {
            $rows->update(['web_merchant' => $merchant]);
            if (!$this->hasCertificate(config('mobile_corvus.web.' . $credentials['environment']))) {
                Log::warning('Web CorvusPay CPS certificate unavailable. Check unresolved reservations manually.', [
                    'order_id' => $order->id, 'environment' => $credentials['environment'],
                ]);
            }
        }
    }

    // Server-to-server CPS v1.6. A null result is indeterminate, never a decline.
    public function status(Order $order, ?CorvusPaymentAttempt $attempt): ?array
    {
        if ($order->source === 'web' && !$attempt) {
            $credentials = (new Corvus($order))->statusMerchant();
            $environment = $credentials['environment'];
            $config = config('mobile_corvus.web.' . $environment);
            $storeId = $credentials['shop_id'];
            $merchant = DB::table('checkout_reservations')->where('order_id', $order->id)->value('web_merchant');
            if ($merchant !== $environment . ':' . $storeId) {
                return null;
            }
            $key = $credentials['secret_key'];
            $number = (string) $order->id;
            $amount = (int) round($order->total * 100);
        } elseif ($order->source === 'ios' && $attempt && $this->matchesStore($attempt) && !app()->environment('production')) {
            $environment = 'test';
            $config = config('mobile_corvus.test');
            $storeId = $attempt->store_id;
            $key = $config['secret'];
            $number = $attempt->order_number;
            $amount = $attempt->amount_cents;
        } else {
            return null;
        }

        if (!$key || !$storeId || !$this->hasCertificate($config)) {
            return null;
        }

        $timestamp = now('Europe/Zagreb')->format('YmdHis');
        $fields = [
            'store_id' => $storeId,
            'order_number' => $number,
            'currency_code' => '978',
            'timestamp' => $timestamp,
            'version' => '1.6',
            'hash' => sha1($key . $number . $storeId . '978' . $timestamp . '1.6'),
        ];

        try {
            $response = $this->client($config)->asForm()->post(self::CPS_URL[$environment], $fields);
            if (!$response->ok()) {
                return null;
            }

            return $this->parseStatus($response->body(), $number, $amount, $storeId);
        } catch (Throwable $e) {
            return null;
        }
    }

    private function parseStatus(string $body, string $number, int $amount, string $storeId): ?array
    {
        if (strlen($body) > 65536 || stripos($body, '<!DOCTYPE') !== false) {
            return null;
        }

        $xml = @simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET);
        if (!$xml || $xml->getName() !== 'trans-status'
            || (string) $xml->{'order-number'} !== $number
            || (isset($xml->{'store-id'}) && (string) $xml->{'store-id'} !== $storeId)) {
            return null;
        }

        $code = (string) $xml->{'response-code'};
        $status = strtolower((string) $xml->status);
        $approval = (string) $xml->{'approval-code'};
        $reference = (string) $xml->{'reference-number'};
        if ($code === '930' && in_array($status, ['', 'not_found', 'not found'], true)
            && !$approval && !$reference && in_array((string) $xml->{'currency-code'}, ['', '978'], true)
            && in_array((string) $xml->{'transaction-amount'}, ['', '0', (string) $amount], true)) {
            return ['state' => 'missing', 'code' => $code];
        }
        if ((string) $xml->{'currency-code'} !== '978'
            || (string) $xml->{'transaction-amount'} !== (string) $amount
            || !preg_match('/^\d{1,12}$/D', $code) || !preg_match('/^[a-zA-Z0-9._-]{0,64}$/D', $reference)
            || !preg_match('/^[a-zA-Z0-9 -]{0,32}$/D', $approval)) {
            return null;
        }

        if ($status === 'completed' && $code === '0' && trim($approval) !== '') {
            $state = 'paid';
        } elseif ($status === 'declined' && $approval === '' && Corvus::isDefiniteDecline($code)) {
            $state = 'declined';
        } elseif (in_array($status, ['cancelled', 'canceled', 'reversed'], true) && $code === '0') {
            $state = 'cancelled';
        } else {
            return null;
        }

        return compact('state', 'code', 'approval', 'reference');
    }
}
