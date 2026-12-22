<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Exceptions\MobileException;
use App\Services\Mobile\CorvusPayments;
use App\Services\Mobile\OrderAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CorvusController
{
    private CorvusPayments $payments;
    private OrderAccess $access;

    public function __construct(CorvusPayments $payments, OrderAccess $access)
    {
        $this->payments = $payments;
        $this->access = $access;
    }

    public function initialize(Request $request, int $orderId): JsonResponse
    {
        $order = $this->access->forPayment($request, $orderId);
        $key = (string) $request->header('Idempotency-Key');
        if (!preg_match('/^[A-Za-z0-9._:-]{16,128}$/D', $key)) {
            throw new MobileException('invalid_idempotency_key', 'Potreban je valjan Idempotency-Key.', 422,
                'A valid Idempotency-Key is required.');
        }

        return $this->respond($this->payments->initialize($order, $key));
    }

    public function confirm(Request $request, int $orderId): JsonResponse
    {
        $order = $this->access->forPayment($request, $orderId);
        $fields = $request->validate([
            'paymentId' => 'required|string|max:255',
            'status' => 'required|in:ok,nok',
            'errorCode' => 'present|nullable|string|max:64',
            'displayMessage' => 'present|nullable|string|max:1024',
            'signature' => 'present|required_if:status,ok|nullable|string|max:64',
            'approvalCode' => 'present|required_if:status,ok|nullable|string|max:32',
        ]);
        // The global TrimStrings and ConvertEmptyStringsToNull middleware
        // change signed field values. Verify the original six strings only.
        $raw = json_decode($request->getContent(), true);
        $result = is_array($raw) ? array_intersect_key($raw, $fields) : [];
        if (count($result) !== 6 || count(array_filter($result, 'is_string')) !== 6) {
            throw new MobileException('invalid_payment_result', 'Rezultat plaćanja nije valjan.', 422,
                'Invalid payment result.');
        }

        return $this->respond($this->payments->check($order, $result));
    }

    public function status(Request $request, int $orderId): JsonResponse
    {
        return $this->respond($this->payments->check($this->access->forPayment($request, $orderId)));
    }

    private function respond(array $result): JsonResponse
    {
        return response()->json($result, in_array($result['state'], ['initializing', 'pending'], true) ? 202 : 200);
    }
}
