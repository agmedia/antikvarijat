const mix = require('laravel-mix');
mix.js('resources/js/front/cart/app.js', 'public/js/cart.js').vue().disableNotifications();
