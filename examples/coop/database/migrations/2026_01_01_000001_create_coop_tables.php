<?php

declare(strict_types=1);

use Lyn\Db\Schema;
use Lyn\Db\Table;

return [
    'up' => static function (): void {
        Schema::create('coop_state', static function (Table $t): void {
            $t->string('key')->unique();
            $t->json('value');
        }, ifNotExists: true);

        Schema::create('sessions', static function (Table $t): void {
            $t->string('sid')->unique();
            $t->integer('member_id')->nullable();
            $t->string('created_at')->nullable();
            $t->json('payload');
        }, ifNotExists: true);

        Schema::create('members', static function (Table $t): void {
            $t->integer('id')->unique();
            $t->string('member_no')->nullable();
            $t->string('full_name')->nullable();
            $t->string('email')->nullable();
            $t->string('status')->nullable();
            $t->boolean('is_director')->default(false);
            $t->string('board_role')->nullable();
            $t->boolean('is_employee')->default(false);
            $t->string('staff_role')->nullable();
            $t->float('share_capital')->default(0);
            $t->float('savings_balance')->default(0);
            $t->json('payload');
        }, ifNotExists: true);

        Schema::create('loan_configs', static function (Table $t): void {
            $t->integer('id')->unique();
            $t->string('code')->nullable();
            $t->string('name')->nullable();
            $t->string('category')->nullable();
            $t->float('interest_rate')->default(0);
            $t->float('max_amount')->default(0);
            $t->json('payload');
        }, ifNotExists: true);

        Schema::create('loans', static function (Table $t): void {
            $t->integer('id')->unique();
            $t->string('loan_no')->nullable();
            $t->integer('member_id')->nullable();
            $t->integer('config_id')->nullable();
            $t->float('principal')->default(0);
            $t->float('balance')->default(0);
            $t->string('status')->nullable();
            $t->json('payload');
        }, ifNotExists: true);

        Schema::create('co_maker_requests', static function (Table $t): void {
            $t->integer('id')->unique();
            $t->integer('loan_id')->nullable();
            $t->integer('co_maker_id')->nullable();
            $t->string('status')->nullable();
            $t->json('payload');
        }, ifNotExists: true);

        Schema::create('store_products', static function (Table $t): void {
            $t->integer('id')->unique();
            $t->string('sku')->nullable();
            $t->string('name')->nullable();
            $t->string('category')->nullable();
            $t->float('price')->default(0);
            $t->integer('stock')->default(0);
            $t->json('payload');
        }, ifNotExists: true);

        Schema::create('store_orders', static function (Table $t): void {
            $t->integer('id')->unique();
            $t->string('order_no')->nullable();
            $t->integer('member_id')->nullable();
            $t->float('total')->default(0);
            $t->string('status')->nullable();
            $t->json('payload');
        }, ifNotExists: true);

        Schema::create('petty_cash_vouchers', static function (Table $t): void {
            $t->integer('id')->unique();
            $t->string('voucher_no')->nullable();
            $t->float('amount')->default(0);
            $t->string('status')->nullable();
            $t->json('payload');
        }, ifNotExists: true);

        Schema::create('petty_cash_replenishments', static function (Table $t): void {
            $t->integer('id')->unique();
            $t->float('amount')->default(0);
            $t->string('status')->nullable();
            $t->json('payload');
        }, ifNotExists: true);

        Schema::create('board_resolutions', static function (Table $t): void {
            $t->integer('id')->unique();
            $t->string('resolution_no')->nullable();
            $t->string('title')->nullable();
            $t->string('status')->nullable();
            $t->json('payload');
        }, ifNotExists: true);

        Schema::create('raffles', static function (Table $t): void {
            $t->integer('id')->unique();
            $t->string('title')->nullable();
            $t->float('ticket_price')->default(0);
            $t->string('status')->nullable();
            $t->json('payload');
        }, ifNotExists: true);

        Schema::create('savings_txns', static function (Table $t): void {
            $t->integer('id')->unique();
            $t->integer('member_id')->nullable();
            $t->string('type')->nullable();
            $t->float('amount')->default(0);
            $t->float('balance_after')->default(0);
            $t->string('created_at')->nullable();
            $t->json('payload');
        }, ifNotExists: true);

        Schema::create('audit_logs', static function (Table $t): void {
            $t->integer('id')->unique();
            $t->integer('actor_id')->nullable();
            $t->string('action')->nullable();
            $t->string('entity')->nullable();
            $t->string('created_at')->nullable();
            $t->json('payload');
        }, ifNotExists: true);
    },
    'down' => static function (): void {
        foreach ([
            'audit_logs', 'savings_txns', 'raffles', 'board_resolutions',
            'petty_cash_replenishments', 'petty_cash_vouchers', 'store_orders',
            'store_products', 'co_maker_requests', 'loans', 'loan_configs',
            'members', 'sessions', 'coop_state',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    },
];
