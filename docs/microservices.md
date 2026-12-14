# Microservices & `--split` Mode

Lyn lets you start as a clean monolith and split heavy server functions (`billing`, `reports`, `ai`, `exports`) onto dedicated worker processes with **zero code changes** — offloading CPU/IO load from your primary instance.

## 1. Annotate functions with `#[Service('name')]`

```php
<?php

namespace App\Ui\Pages;

use Lyn\Service;

#[Service('billing')]
function charge_invoice(int $invoiceId): array
{
    // Runs locally in dev, or on dedicated `billing` nodes in --split mode
    return ['charged' => $invoiceId, 'node' => \Lyn\Service\Mesh::selfName()];
}
```

## 2. Run in `--split` Mode Locally

One command discovers every `#[Service('...')]` function in your project, spawns isolated PHP worker processes per service, generates a shared `INTERNAL_SERVICE_KEY`, and wires the primary gateway to offload those RPCs automatically:

```bash
# Auto-spawn 1 worker per #[Service] + primary gateway on :8080
vendor/bin/lyn serve --split

# Spawn 2 round-robin replicas per service with automatic failover
vendor/bin/lyn serve --split --replicas 2 --port 8080

# Or run a single isolated service node manually
vendor/bin/lyn serve --service billing --port 8081
```

## 3. Production Deployment (`lyn split:plan`)

Generate the exact worker commands and environment variables for systemd, Docker, Kubernetes, or Limer:

```bash
vendor/bin/lyn split:plan --replicas 2 --port 8080
```

Set these environment variables on your nodes (no `bootstrap.php` wiring needed — `Mesh::bootFromEnv()` auto-configures on boot):

- **On each service worker**:
  ```bash
  LYN_SERVICE=billing
  INTERNAL_SERVICE_KEY=your-shared-secret
  ```
  Isolated service workers execute **only** functions belonging to their own `#[Service('billing')]` and reject unrelated RPC calls with `403 Forbidden`.
- **On the primary gateway**:
  ```bash
  LYN_SERVICE=gateway
  INTERNAL_SERVICE_KEY=your-shared-secret
  LYN_SPLIT_SERVICES='{"billing":["http://10.0.0.11:8081/_lyn/rpc","http://10.0.0.12:8081/_lyn/rpc"],"reports":["http://10.0.0.13:8082/_lyn/rpc"]}'
  ```
  (Compact syntax is also supported: `billing=http://10.0.0.11:8081/_lyn/rpc,http://10.0.0.12:8081/_lyn/rpc;reports=http://10.0.0.13:8082/_lyn/rpc`.)

## Built-In Resilience & Security

- **Signed JWT Propagation**: Every gateway → worker RPC carries a short-lived HMAC-signed `Authorization: Bearer` token with the caller's `Auth::user()` context and `X-Lyn-Service` identity.
- **Round-Robin + Automatic Failover**: Passing multiple replica URLs to `Mesh::register()` or `LYN_SPLIT_SERVICES` distributes calls round-robin and automatically fails over to the next replica on 5xx or network failure.
- **Zero-Overhead When Unused**: Apps that don't set `LYN_SERVICE` or `LYN_SPLIT_SERVICES` pay zero routing overhead.

## Common Snippets

### Manual Mesh Registration (Custom Timeouts, Retries & Prefixes)

```php
// bootstrap.php
use Lyn\Config\Env;
use Lyn\Service\Mesh;

Mesh::identify('gateway');
Mesh::register(
    name: 'billing',
    url: ['http://10.0.0.11:8081/_lyn/rpc', 'http://10.0.0.12:8081/_lyn/rpc'],
    secret: Env::require('INTERNAL_SERVICE_KEY'),
    prefixes: ['App\\Billing\\'],
    timeoutSeconds: 8,
    retries: 2,
);

// Direct server-to-server call from any PHP code
$receipt = Mesh::call('billing', 'App\\Billing\\charge', [42, 1999]);
```

### Systemd Template for Production Split Workers

```ini
# /etc/systemd/system/lyn-billing@.service
[Unit]
Description=Lyn Billing Service Replica (%i)
After=network.target

[Service]
User=www-data
WorkingDirectory=/srv/myapp
Environment=LYN_SERVICE=billing
Environment=INTERNAL_SERVICE_KEY=replace-with-strong-secret
ExecStart=/usr/bin/php -d opcache.enable_cli=1 -S 127.0.0.1:%i -t public public/index.php
Restart=always

[Install]
WantedBy=multi-user.target
```

```bash
systemctl enable --now lyn-billing@8081 lyn-billing@8082
```
