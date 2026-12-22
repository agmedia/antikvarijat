<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>CorvusPay</title>
</head>
<body>
    <form id="corvus" action="{{ $data['action'] }}" method="post">
        @foreach($data['fields'] as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <button type="submit">{{ __('front.checkout.complete_purchase') }}</button>
    </form>
    <script>document.getElementById('corvus').submit()</script>
</body>
</html>
