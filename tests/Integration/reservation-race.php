<?php

use App\Exceptions\StockUnavailableException;
use App\Services\CheckoutStockService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

[$script, $socket, $mode] = $argv;
$sqlite = substr($socket, -7) === '.sqlite';
if (!preg_match('~^/tmp/biblos-reservation\.[a-zA-Z0-9]+/test\.(sock|sqlite)$~D', $socket)
    || filetype($socket) !== ($sqlite ? 'file' : 'socket') || getenv('APP_ENV') !== 'testing') {
    throw new RuntimeException('Run reservation-race.sh with a private local test socket.');
}
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'race', 'database.connections.race' => $sqlite ? ['driver' => 'sqlite', 'database' => $socket] : [
    'driver' => 'mysql', 'unix_socket' => $socket, 'database' => 'reservation_race',
    'username' => 'root', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
]]);
if ($mode === 'setup') {
    $engine = $sqlite ? '' : ' ENGINE=InnoDB';
    DB::statement('CREATE TABLE orders (id BIGINT PRIMARY KEY, checkout_processed_at timestamp NULL)'.$engine);
    DB::statement('CREATE TABLE products (id BIGINT PRIMARY KEY, quantity INT, status INT)'.$engine);
    DB::statement('CREATE TABLE order_products (order_id BIGINT PRIMARY KEY, product_id BIGINT, quantity INT)'.$engine);
    (require database_path('migrations/2026_12_22_110000_create_checkout_reservations.php'))->up();
    DB::statement("INSERT INTO orders (id, source) VALUES (1, 'web'), (2, 'ios')");
    DB::statement('INSERT INTO products VALUES (1, 1, 1)');
    DB::statement('INSERT INTO order_products VALUES (1, 1, 1), (2, 1, 1)');
    exit;
}
if ($mode === 'verify') {
    $rows = DB::table('checkout_reservations')->join('orders', 'orders.id', '=', 'order_id')->pluck('source')->all();
    if ($rows !== [$argv[3]] || DB::table('products')->value('quantity') != 1) {
        throw new RuntimeException('Wrong winner or a premature stock decrement.');
    }
    echo "PASS: {$argv[3]} held the last copy, the competing channel was blocked.\n";
    DB::table('checkout_reservations')->delete();
    exit;
}
$id = $mode === 'web' ? 1 : 2;
$stock = app(CheckoutStockService::class);
if ($argv[3] === 'first') {
    DB::transaction(function () use ($stock, $id, $socket) {
        $stock->reserve($id);
        touch($socket.'.locked');
        for ($i = 0; $i < 150 && !file_exists($socket.'.waiting'); ++$i) {
            usleep(50000);
        }
        if (!file_exists($socket.'.waiting')) {
            throw new RuntimeException('The second worker never reached the stock check.');
        }
        usleep(300000);
    });
} else {
    try {
        DB::transaction(function () use ($stock, $id, $socket) {
            // Establish a stale consistent-read snapshot before the first transaction commits.
            if (DB::getDriverName() !== 'sqlite') {
                DB::table('checkout_reservations')->count();
            }
            touch($socket.'.waiting');
            if (DB::getDriverName() === 'sqlite') {
                // SQLite serializes writers at the first write, equivalent to inserting a
                // new checkout order before reserve(). InnoDB uses the service row locks.
                DB::statement('UPDATE orders SET source = source WHERE id = ?', [$id]);
            }
            $stock->reserve($id);
        });
        throw new RuntimeException('Both workers reserved the same copy.');
    } catch (StockUnavailableException $e) {
        exit(0);
    }
}
