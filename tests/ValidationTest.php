<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Runtime\ServerRegistry;
use Lyn\Validation\ValidationError;
use Lyn\Validation\Validator;

final class ValidationTest
{
    public function run(): void
    {
        Db::reset();
        Db::connect('sqlite::memory:');
        Schema::create('accounts', static function (Table $t): void {
            $t->id();
            $t->string('email')->unique();
        });
        Db::table('accounts')->insert(['email' => 'taken@example.com']);

        // 1. Valid payload strips unvalidated keys (prevents mass assignment)
        $clean = validate([
            'email' => 'new@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'age' => 25,
            'flag' => '0',
            'zero' => 0,
            'false_val' => false,
            'is_admin' => true, // NOT in rules -> must be stripped!
        ], [
            'email' => 'required|email|unique:accounts,email',
            'password' => 'required|string|min:8|confirmed',
            'age' => 'required|int|between:18,99',
            'flag' => 'required|string',
            'zero' => 'required|int',
            'false_val' => 'required|bool',
            'nickname' => 'sometimes|string|min:2',
            'bio' => 'nullable|string|max:10',
        ]);
        Assert::same('new@example.com', $clean['email'], 'validated email returned');
        Assert::same(false, array_key_exists('is_admin', $clean), 'unvalidated field stripped');
        Assert::same('0', $clean['flag'], '"0" satisfies required');
        Assert::same(0, $clean['zero'], '0 satisfies required');
        Assert::same(false, $clean['false_val'], 'false satisfies required');

        // 2. UTF-8 multibyte min/max, regex with pipe, dot-notation & wildcards
        $nested = validate([
            'user' => ['name' => 'José'],
            'code' => 'beta',
            'items' => [
                ['qty' => 2],
                ['qty' => 5],
            ],
        ], [
            'user.name' => 'required|string|min:4|max:4', // 4 UTF-8 chars, 5 bytes
            'code' => 'required|regex:/^(alpha|beta)$/',
            'items.*.qty' => 'required|int|min:1',
        ]);
        Assert::same('José', $nested['user']['name'], 'UTF-8 mb_strlen check');
        Assert::same(5, $nested['items'][1]['qty'], 'wildcard array validation');

        // 3. Unique with ignore ID + exists rule
        $ok = validate(['email' => 'taken@example.com', 'account_id' => 1], [
            'email' => 'required|unique:accounts,email,1',
            'account_id' => 'required|exists:accounts,id',
        ]);
        Assert::same('taken@example.com', $ok['email'], 'unique ignores own id');

        // 4. Failures throw ValidationError (HTTP 422 RpcError) with structured errors
        $caught = null;
        try {
            validate([
                'email' => 'taken@example.com',
                'url' => 'javascript:alert(1)',
                'items' => [['qty' => 0]],
            ], [
                'email' => 'required|email|unique:accounts,email',
                'url' => 'required|url',
                'items.*.qty' => 'required|int|min:1',
            ]);
        } catch (ValidationError $e) {
            $caught = $e;
        }
        Assert::true($caught instanceof ValidationError, 'throws ValidationError');
        Assert::same(422, $caught->status, 'HTTP 422 status');
        Assert::true(isset($caught->errors['email']), 'email unique failed');
        Assert::true(isset($caught->errors['url']), 'javascript: URL rejected');
        Assert::true(isset($caught->errors['items.0.qty']), 'wildcard item error keyed');

        // 5. Seamless 422 mapping in ServerRegistry RPC
        ServerRegistry::reset();
        ServerRegistry::register('test_validate_rpc', static function (string $email): string {
            $v = validate(['email' => $email], ['email' => 'required|email']);
            return $v['email'];
        });
        $res = ServerRegistry::dispatch(json_encode(['fn' => 'test_validate_rpc', 'args' => ['not-an-email']]));
        Assert::same(422, $res['status'], 'ServerRegistry returns 422 on ValidationError');
        Assert::same(false, $res['body']['ok'], 'ok is false');
        Assert::true(isset($res['body']['data']['errors']['email']), 'field errors sent to browser');

        ServerRegistry::reset();
        Db::reset();
    }
}
