<div class="block block-rounded">
    <div class="block-header block-header-default">
        <h3 class="block-title">Podaci za račun</h3>
    </div>
    <div class="block-content">
        <address class="admin-order-address">
            <strong>{{ $order->payment_fname }} {{ $order->payment_lname }}</strong>
            @if($order->company || $order->oib)
                <div>{{ $order->company }} {{ $order->oib ? ' · OIB '.$order->oib : '' }}</div>
            @endif
            <div>{{ $order->payment_address }}, {{ $order->payment_zip }} {{ $order->payment_city }}, {{ $order->payment_state }}</div>
            <div>{{ $order->payment_phone }} · {{ $order->payment_email }}</div>
        </address>
    </div>
</div>
